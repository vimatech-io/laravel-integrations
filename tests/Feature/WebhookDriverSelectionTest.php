<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Vimatech\Integrations\DriverRegistry;
use Vimatech\Integrations\Events\WebhookReceived;
use Vimatech\Integrations\Events\WebhookRejected;
use Vimatech\Integrations\Exceptions\DriverNotConfigured;
use Vimatech\Integrations\IntegrationManager;
use Vimatech\Integrations\Tests\Fixtures\PaymentSettled;
use Vimatech\Integrations\Tests\Fixtures\StripeGateway;

it('answers 404 when the URL names a driver that is not configured', function (): void {
    Event::fake([PaymentSettled::class]);

    postSigned('integrations/webhooks/einvoice/nope', 'whsec_test')->assertNotFound();

    Event::assertNotDispatched(PaymentSettled::class);
});

it('ignores the URL segment when a capability-level translator verifies', function (string $uri): void {
    configureTranslatorWithDrivers();
    Event::fake([WebhookReceived::class, WebhookRejected::class, PaymentSettled::class]);

    test()->postJson($uri, ['events' => [['reference' => 'r-1', 'amount' => 500]]], ['X-Token' => 'ok'])
        ->assertOk()
        ->assertJson(['processed' => 1]);
    test()->postJson($uri, ['events' => []], ['X-Token' => 'no'])->assertForbidden();

    Event::assertDispatched(PaymentSettled::class, fn (PaymentSettled $e): bool => $e->webhookDriver() === null);
    Event::assertDispatched(WebhookReceived::class, fn (WebhookReceived $e): bool => $e->driver === null);
    Event::assertDispatched(WebhookRejected::class, fn (WebhookRejected $e): bool => $e->driver === null);
})->with(['integrations/webhooks/mixed/sandbox', 'integrations/webhooks/mixed/live', 'integrations/webhooks/mixed/anything']);

it('refuses webhooks.drivers on a capability-level translator, where it would restrict nothing', function (): void {
    configureTranslatorWithDrivers(['drivers' => ['live']]);
    test()->withoutExceptionHandling();

    test()->postJson('integrations/webhooks/mixed', ['events' => []], ['X-Token' => 'ok']);
})->throws(DriverNotConfigured::class, 'translator');

it('refuses a driver that is configured but not exposed for webhooks', function (): void {
    configureLiveAndSandbox(['live']);
    Event::fake([PaymentSettled::class]);

    postSigned('integrations/webhooks/einvoice/sandbox', 'whsec_sandbox')->assertNotFound();

    Event::assertNotDispatched(PaymentSettled::class);
});

it('accepts the exposed drivers, with or without the segment', function (): void {
    configureLiveAndSandbox(['live']);
    Event::fake([PaymentSettled::class]);

    postSigned('integrations/webhooks/einvoice/live', 'whsec_live', 'inv-1')->assertOk()->assertJson(['processed' => 1]);
    postSigned('integrations/webhooks/einvoice', 'whsec_live', 'inv-2')->assertOk()->assertJson(['processed' => 1]);

    Event::assertDispatchedTimes(PaymentSettled::class, 2);
});

it('refuses the default driver when it is not exposed for webhooks', function (): void {
    configureLiveAndSandbox(['sandbox']);

    postSigned('integrations/webhooks/einvoice', 'whsec_live')->assertNotFound();
});

it('refuses a webhooks.drivers entry that is not a configured driver', function (): void {
    configureLiveAndSandbox(['live', 'livee']);
    test()->withoutExceptionHandling();

    postSigned('integrations/webhooks/einvoice/live', 'whsec_live');
})->throws(DriverNotConfigured::class, 'livee');

it('tells listeners which capability and driver an event came through', function (): void {
    configureLiveAndSandbox(null);
    Event::fake([PaymentSettled::class]);

    postSigned('integrations/webhooks/einvoice/sandbox', 'whsec_sandbox')->assertOk();

    Event::assertDispatched(
        PaymentSettled::class,
        fn (PaymentSettled $e): bool => $e->webhookCapability() === 'einvoice' && $e->webhookDriver() === 'sandbox',
    );
});

it('reports the default driver on events received without a segment', function (): void {
    Event::fake([PaymentSettled::class]);

    postSigned('integrations/webhooks/einvoice', 'whsec_test')->assertOk();

    Event::assertDispatched(PaymentSettled::class, fn (PaymentSettled $e): bool => $e->webhookDriver() === 'stripe_hooks');
});

it('reports no driver on events from a capability-level translator', function (): void {
    Event::fake([PaymentSettled::class]);

    test()->postJson(
        'integrations/webhooks/standalone',
        ['events' => [['reference' => 'r-1', 'amount' => 500]]],
        ['X-Token' => 'ok'],
    )->assertOk();

    Event::assertDispatched(
        PaymentSettled::class,
        fn (PaymentSettled $e): bool => $e->webhookCapability() === 'standalone' && $e->webhookDriver() === null,
    );
});

it('refuses a webhooks.drivers entry that is not a list', function (): void {
    config()->set('integrations.capabilities.einvoice.webhooks.drivers', 'stripe_hooks');
    app()->forgetInstance(DriverRegistry::class);
    app()->forgetInstance(IntegrationManager::class);
    test()->withoutExceptionHandling();

    postSigned('integrations/webhooks/einvoice', 'whsec_test');
})->throws(DriverNotConfigured::class, 'must be a list');

it('refuses a webhooks.drivers entry that is not a driver key', function (): void {
    config()->set('integrations.capabilities.einvoice.webhooks.drivers', ['stripe_hooks', 0]);
    app()->forgetInstance(DriverRegistry::class);
    app()->forgetInstance(IntegrationManager::class);
    test()->withoutExceptionHandling();

    postSigned('integrations/webhooks/einvoice', 'whsec_test');
})->throws(DriverNotConfigured::class, 'must be a list of driver keys');

it('answers 404 when the URL names a configured driver that does not translate webhooks', function (): void {
    config()->set('integrations.capabilities.einvoice.drivers.plain', ['class' => StripeGateway::class]);
    app()->forgetInstance(DriverRegistry::class);
    app()->forgetInstance(IntegrationManager::class);

    postSigned('integrations/webhooks/einvoice/plain', 'whsec_test')->assertNotFound();
});

it('gives one identical 404 for every unreachable webhook URL, so the configuration cannot be enumerated', function (): void {
    config()->set('app.debug', false);
    configureLiveAndSandbox(['live', 'plain']);
    config()->set('integrations.capabilities.einvoice.drivers.plain', ['class' => StripeGateway::class]);
    app()->forgetInstance(DriverRegistry::class);
    app()->forgetInstance(IntegrationManager::class);

    $bodies = array_map(function (string $uri): string {
        $response = postSigned('integrations/webhooks/'.$uri, 'whsec_live');
        $response->assertNotFound();

        return (string) $response->getContent();
    }, ['unknown', 'payments', 'einvoice/nope', 'einvoice/sandbox', 'einvoice/plain']);

    expect(array_unique($bodies))->toHaveCount(1)
        ->and($bodies[0])->not->toContain('einvoice')->not->toContain('sandbox');
});
