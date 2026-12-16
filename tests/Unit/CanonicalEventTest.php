<?php

declare(strict_types=1);

use Vimatech\Integrations\Tests\Fixtures\PaymentSettled;
use Vimatech\Integrations\Tests\Fixtures\SerializingPaymentSettled;

it('records where it was received only once', function (): void {
    $event = new PaymentSettled('inv-1', 1000);
    $event->receivedThrough('payments', 'live');

    expect(fn () => $event->receivedThrough('payments', 'sandbox'))->toThrow(LogicException::class);
    expect($event->webhookDriver())->toBe('live');
});

it('keeps its origin through SerializesModels serialization', function (): void {
    $event = new SerializingPaymentSettled('inv-1');
    $event->receivedThrough('payments', 'live');

    $copy = unserialize(serialize($event));

    expect($copy->webhookCapability())->toBe('payments')
        ->and($copy->webhookDriver())->toBe('live');
});
