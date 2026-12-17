<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Vimatech\Integrations\Contracts\EventKeyStore;
use Vimatech\Integrations\DriverRegistry;
use Vimatech\Integrations\Events\WebhookReceived;
use Vimatech\Integrations\Events\WebhookRejected;
use Vimatech\Integrations\Exceptions\IntegrationException;
use Vimatech\Integrations\IntegrationManager;
use Vimatech\Integrations\Tests\Fixtures\ContainerEventTranslator;
use Vimatech\Integrations\Tests\Fixtures\PaymentSettled;
use Vimatech\Integrations\Tests\Fixtures\RecordsOriginQueued;
use Vimatech\Integrations\Tests\Fixtures\SerializingPaymentSettled;
use Vimatech\Integrations\Tests\Fixtures\SerializingTranslator;

it('verifies, translates and dispatches canonical events', function (): void {
    Event::fake([WebhookReceived::class, PaymentSettled::class]);

    postWebhook([
        ['reference' => 'inv-1', 'amount' => 1000],
        ['reference' => 'inv-2', 'amount' => 2500],
    ])->assertOk()->assertJson(['ok' => true, 'processed' => 2]);

    Event::assertDispatched(WebhookReceived::class);
    Event::assertDispatchedTimes(PaymentSettled::class, 2);
    Event::assertDispatched(
        PaymentSettled::class,
        fn (PaymentSettled $e): bool => $e->reference === 'inv-1' && $e->amount === 1000,
    );
});

it('rejects a request with an invalid signature', function (): void {
    Event::fake([WebhookRejected::class, PaymentSettled::class]);

    postWebhook([['reference' => 'inv-1', 'amount' => 1000]], signature: 'nope')
        ->assertForbidden();

    Event::assertDispatched(WebhookRejected::class);
    Event::assertNotDispatched(PaymentSettled::class);
});

it('is idempotent across repeated deliveries of the same event', function (): void {
    Event::fake([PaymentSettled::class]);

    postWebhook([['reference' => 'inv-1', 'amount' => 1000]])
        ->assertJson(['processed' => 1]);

    // Same idempotency key: should be skipped on redelivery.
    postWebhook([['reference' => 'inv-1', 'amount' => 1000]])
        ->assertJson(['processed' => 0]);

    Event::assertDispatchedTimes(PaymentSettled::class, 1);
});

it('returns 404 when webhooks are disabled for the capability', function (): void {
    test()->postJson('integrations/webhooks/payments', ['events' => []], ['X-Signature' => 'whsec_test'])
        ->assertNotFound();
});

it('reports the resolved default driver in the received event', function (): void {
    Event::fake([WebhookReceived::class]);

    postWebhook([['reference' => 'inv-1', 'amount' => 1000]]);

    Event::assertDispatched(
        WebhookReceived::class,
        fn (WebhookReceived $e): bool => $e->driver === 'stripe_hooks',
    );
});

it('uses a capability-level configured translator class', function (): void {
    Event::fake([WebhookReceived::class, PaymentSettled::class]);

    test()->postJson(
        'integrations/webhooks/standalone',
        ['events' => [['reference' => 'r-1', 'amount' => 500]]],
        ['X-Token' => 'ok'],
    )->assertOk()->assertJson(['processed' => 1]);

    Event::assertDispatched(PaymentSettled::class);
    // A configured translator is capability-level, so no driver is reported.
    Event::assertDispatched(WebhookReceived::class, fn (WebhookReceived $e): bool => $e->driver === null);
});

it('fails when the resolved driver is not a webhook translator', function (): void {
    test()->withoutExceptionHandling();

    test()->postJson('integrations/webhooks/broken_hooks', ['events' => []], ['X-Signature' => 'x']);
})->throws(IntegrationException::class);

it('lets the provider retry an event whose listener failed', function (): void {
    $calls = 0;
    Event::listen(PaymentSettled::class, function () use (&$calls): void {
        if (++$calls === 1) {
            throw new RuntimeException('listener failed');
        }
    });

    postWebhook([['reference' => 'inv-1', 'amount' => 1000]])->assertServerError();

    postWebhook([['reference' => 'inv-1', 'amount' => 1000]])
        ->assertOk()
        ->assertJson(['processed' => 1]);

    expect($calls)->toBe(2);
});

it('releases only the event whose listener failed', function (): void {
    $seen = [];
    Event::listen(PaymentSettled::class, function (PaymentSettled $event) use (&$seen): void {
        $seen[] = $event->reference;

        if ($seen === ['inv-1', 'inv-2']) {
            throw new RuntimeException('listener failed');
        }
    });

    $events = [['reference' => 'inv-1', 'amount' => 1], ['reference' => 'inv-2', 'amount' => 2]];

    postWebhook($events)->assertServerError();
    postWebhook($events)->assertOk()->assertJson(['processed' => 1]);

    expect($seen)->toBe(['inv-1', 'inv-2', 'inv-2']);
});

it('refuses an event_ttl that would treat every event as a duplicate', function (mixed $ttl): void {
    config()->set('integrations.webhooks.event_ttl', $ttl);
    test()->withoutExceptionHandling();

    postWebhook([['reference' => 'inv-1', 'amount' => 1000]]);
})->with([0, -1, 'one day', 1.5])->throws(InvalidArgumentException::class, 'event_ttl');

it('accepts an event_ttl read from the environment as a string', function (): void {
    config()->set('integrations.webhooks.event_ttl', '259200');

    postWebhook([['reference' => 'inv-1', 'amount' => 1000]])->assertJson(['processed' => 1]);
});

it('rethrows the listener failure when releasing its key fails too, and reports the release failure', function (): void {
    createEventsTable();
    config()->set('integrations.webhooks.event_store', 'database');
    app()->forgetInstance(EventKeyStore::class);
    Exceptions::fake();
    test()->withoutExceptionHandling();

    Event::listen(PaymentSettled::class, function (): void {
        Schema::drop('integration_webhook_events');

        throw new RuntimeException('listener failed');
    });

    expect(fn () => postWebhook([['reference' => 'inv-1', 'amount' => 1000]]))
        ->toThrow(RuntimeException::class, 'listener failed');

    Exceptions::assertReported(QueryException::class);
});

it('hands the origin to a queued listener of an event using SerializesModels', function (): void {
    config()->set('queue.default', 'sync');
    config()->set('integrations.capabilities.queued', [
        'default' => 'live',
        'drivers' => ['live' => ['class' => SerializingTranslator::class]],
        'webhooks' => ['enabled' => true],
    ]);
    app()->forgetInstance(DriverRegistry::class);
    app()->forgetInstance(IntegrationManager::class);
    RecordsOriginQueued::$seen = [];
    Event::listen(SerializingPaymentSettled::class, RecordsOriginQueued::class);

    test()->postJson('integrations/webhooks/queued/live', ['reference' => 'inv-1'])->assertOk();

    expect(RecordsOriginQueued::$seen)->toBe([['queued', 'live']]);
});

it('leaves the key unclaimed when recording the origin fails', function (): void {
    $event = new PaymentSettled('inv-recorded', 1);
    $event->receivedThrough('elsewhere', null);
    app()->instance('integrations.test.event', $event);
    config()->set('integrations.capabilities.einvoice.webhooks.translator', ContainerEventTranslator::class);
    app()->forgetInstance(DriverRegistry::class);
    app()->forgetInstance(IntegrationManager::class);

    test()->postJson('integrations/webhooks/einvoice', [])->assertServerError();

    expect(app(EventKeyStore::class)->acquire($event->idempotencyKey(), 60))->toBeTrue();
});

it('refuses a bad event_ttl before verifying or announcing the delivery', function (): void {
    config()->set('integrations.webhooks.event_ttl', 0);
    Event::fake([WebhookReceived::class, WebhookRejected::class]);

    postWebhook([['reference' => 'inv-1', 'amount' => 1000]], signature: 'nope')->assertServerError();
    postWebhook([['reference' => 'inv-1', 'amount' => 1000]])->assertServerError();

    Event::assertNotDispatched(WebhookReceived::class);
    Event::assertNotDispatched(WebhookRejected::class);
});
