<?php

declare(strict_types=1);

use Vimatech\Integrations\Tests\Fixtures\PaymentSettled;

it('records where it was received only once', function (): void {
    $event = new PaymentSettled('inv-1', 1000);
    $event->receivedThrough('payments', 'live');

    expect(fn () => $event->receivedThrough('payments', 'sandbox'))->toThrow(LogicException::class);
    expect($event->webhookDriver())->toBe('live');
});
