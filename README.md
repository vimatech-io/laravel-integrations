<a href="https://vimatech.io/open-source">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="https://vimatech.io/packages/header/laravel-integrations/dark.webp">
    <img alt="Laravel Integrations" src="https://vimatech.io/packages/header/laravel-integrations/light.webp">
  </picture>
</a>

# One place to plug in external providers

[![CI](https://github.com/vimatech-io/laravel-integrations/actions/workflows/ci.yml/badge.svg)](https://github.com/vimatech-io/laravel-integrations/actions/workflows/ci.yml)
[![Latest Version on Packagist](https://img.shields.io/packagist/v/vimatech/laravel-integrations.svg)](https://packagist.org/packages/vimatech/laravel-integrations)
[![Total Downloads](https://img.shields.io/packagist/dt/vimatech/laravel-integrations.svg)](https://packagist.org/packages/vimatech/laravel-integrations)
[![License](https://img.shields.io/packagist/l/vimatech/laravel-integrations.svg)](https://packagist.org/packages/vimatech/laravel-integrations)



Add a provider with one adapter class and one config entry. Your business logic, routing and webhook code stay as they are.

## Why Laravel Integrations?

External providers tend to leak into business logic: a `match ($country)` here, a hard-coded SDK client there, a webhook controller for each vendor. With this package, your code depends on a capability contract, such as `einvoice` or `payments`. Config and runtime context decide which provider serves it. To swap or add a provider, you change config only.

```php
Integrations::for('einvoice')->resolve(['country' => $invoice->country]);
```

## Features

| Feature | Supported |
| --- | --- |
| Config-driven drivers (ports and adapters) | Yes |
| Context routing and per-tenant driver overrides | Yes |
| Shared inbound webhook pipeline with canonical events | Yes |
| Webhook de-duplication (cache or database) | Yes |
| Pluggable credential storage | Yes |
| Test fakes and driver-usage assertions | Yes |
| Long-lived workers (Octane, FrankenPHP, queue) | Yes |
| Concrete vendors, business logic and UI | No (you own them) |

## Requirements

- PHP 8.3, 8.4 or 8.5
- Laravel 12 or 13

## Installation

```bash
composer require vimatech/laravel-integrations
```

The service provider is auto-discovered. Publish the config:

```bash
php artisan vendor:publish --tag=integrations-config
```

Publish the migration only if you use the `database` webhook event store:

```bash
php artisan vendor:publish --tag=integrations-migrations
```

## Quick start

**1. Define the capability contract** in your app. It extends the `Driver` marker:

```php
use Vimatech\Integrations\Contracts\Driver;

interface EInvoiceNetwork extends Driver
{
    public function send(Invoice $invoice): string;
}
```

**2. Write an adapter.** Its constructor receives the resolved config array:

```php
final class ChorusProAdapter implements EInvoiceNetwork
{
    public function __construct(private array $config) {}

    public function send(Invoice $invoice): string
    {
        // Talk to the provider with $this->config['api_key'].
    }
}
```

**3. Register it** in `config/integrations.php`:

```php
'capabilities' => [
    'einvoice' => [
        'default' => 'chorus_pro',
        'drivers' => [
            'chorus_pro' => [
                'class'   => \App\Integrations\ChorusProAdapter::class,
                'api_key' => env('CHORUS_PRO_KEY'),
            ],
        ],
    ],
],
```

**4. Resolve it:**

```php
use Vimatech\Integrations\Facades\Integrations;

$driver = Integrations::driver('einvoice');
$driver->send($invoice);
```

Must know:

- Webhook delivery is at least once: make every listener of a canonical event idempotent, or a retry can run it twice.
- Set `webhooks.drivers` on every capability that has more than one driver, or a sandbox secret can sign events your live listeners receive.
- Never share a driver key between credentials that differ per tenant in a long-lived worker: one tenant would get the other's credentials.

## Documentation

- [Concepts](https://github.com/vimatech-io/laravel-integrations/blob/main/docs/concepts.md): what each class does, building an adapter yourself, the `integrations:list` command.
- [Routing](https://github.com/vimatech-io/laravel-integrations/blob/main/docs/routing.md): how to resolve a driver by key, context or tenant.
- [Webhooks](https://github.com/vimatech-io/laravel-integrations/blob/main/docs/webhooks.md): translators, canonical events and the request pipeline.
- [Webhook delivery](https://github.com/vimatech-io/laravel-integrations/blob/main/docs/webhook-delivery.md): event TTL, event stores, pruning and retries.
- [Credentials](https://github.com/vimatech-io/laravel-integrations/blob/main/docs/credentials.md): encrypted credentials, key rotation and other backends.
- [Testing your code](https://github.com/vimatech-io/laravel-integrations/blob/main/docs/testing-your-code.md): the fake and its assertions.
- [Octane and workers](https://github.com/vimatech-io/laravel-integrations/blob/main/docs/octane.md): what stays in memory and how to keep tenants apart.
- [Configuration](https://github.com/vimatech-io/laravel-integrations/blob/main/docs/configuration.md): the published config file.

## Testing

```bash
composer test     # Pest + orchestra/testbench
composer format   # Laravel Pint
composer analyse  # PHPStan (level max) + Larastan
```

## Changelog

See [CHANGELOG](https://github.com/vimatech-io/laravel-integrations/blob/main/CHANGELOG.md). Upgrade notes for each version are listed there.

## Contributing

Contributions are welcome. Run `composer test`, `composer analyse` and `composer format` before you open a pull request. See [CONTRIBUTING](https://github.com/vimatech-io/laravel-integrations/blob/main/CONTRIBUTING.md).

## Security

Do not open a public issue for a vulnerability. Follow the [security policy](https://github.com/vimatech-io/laravel-integrations/blob/main/SECURITY.md).

## License

MIT. See the [license file](https://github.com/vimatech-io/laravel-integrations/blob/main/LICENSE).

## Credits

Built and maintained by [Vimatech](https://vimatech.io).
Created by [Adel Zemzemi](https://adelzemzemi.com/?utm_source=github&utm_medium=package&utm_campaign=laravel-integrations), senior software and AI engineer, Laravel specialist.
