<?php

declare(strict_types=1);

use Vimatech\Integrations\DriverRegistry;
use Vimatech\Integrations\Facades\Integrations;
use Vimatech\Integrations\Tests\Fixtures\AdyenGateway;

it('builds a driver once and reuses it across units of work', function (): void {
    $first = Integrations::driver('payments', 'stripe');

    expect(Integrations::driver('payments', 'stripe'))->toBe($first);
});

it('re-reads the configuration after forgetDrivers()', function (): void {
    expect(Integrations::driver('payments', 'stripe')->config()['api_key'])->toBe('sk_test_stripe');

    config()->set('integrations.capabilities.payments.drivers.stripe.api_key', 'sk_tenant_b');
    config()->set('integrations.capabilities.payments.drivers.mollie', ['class' => AdyenGateway::class]);
    Integrations::forgetDrivers();

    expect(Integrations::driver('payments', 'stripe')->config()['api_key'])->toBe('sk_tenant_b')
        ->and(Integrations::driver('payments', 'mollie'))->toBeInstanceOf(AdyenGateway::class)
        ->and(app(DriverRegistry::class)->drivers('payments'))->toHaveKey('mollie');
});
