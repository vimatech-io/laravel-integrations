<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;
use Vimatech\Integrations\DriverRegistry;
use Vimatech\Integrations\Facades\Integrations;
use Vimatech\Integrations\IntegrationManager;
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

it('re-reads the request configuration when the manager was resolved at boot', function (): void {
    $base = app();
    $base->make(IntegrationManager::class);

    $sandbox = clone $base;
    $sandbox->instance('config', clone $base['config']);
    $sandbox->instance('app', $sandbox);
    $sandbox->instance(Container::class, $sandbox);
    Container::setInstance($sandbox);
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($sandbox);

    try {
        config()->set('integrations.capabilities.payments.drivers.stripe.api_key', 'sk_tenant_b');
        Integrations::forgetDrivers();

        expect(Integrations::driver('payments', 'stripe')->config()['api_key'])->toBe('sk_tenant_b');
    } finally {
        Container::setInstance($base);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($base);
    }
});

it('serves webhooks from the registry the manager holds', function (): void {
    app(IntegrationManager::class);
    app()->instance(DriverRegistry::class, new DriverRegistry([]));

    postWebhook([['reference' => 'inv-1', 'amount' => 1000]])->assertOk()->assertJson(['processed' => 1]);
});
