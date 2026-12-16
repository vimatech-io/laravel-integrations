<?php

declare(strict_types=1);

use Vimatech\Integrations\DriverRegistry;
use Vimatech\Integrations\Facades\Integrations;
use Vimatech\Integrations\Tests\Fixtures\AdyenGateway;

it('keeps serving the cached driver across two units of work', function (): void {
    Integrations::driver('payments', 'stripe');

    config()->set('integrations.capabilities.payments.drivers.stripe.api_key', 'sk_tenant_b');

    expect(Integrations::driver('payments', 'stripe')->config()['api_key'])->toBe('sk_test_stripe');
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
