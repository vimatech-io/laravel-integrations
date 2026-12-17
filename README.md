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

The package builds on Laravel's `Manager` and driver pattern. It adds two things: **context routing** (pick a driver by country, tenant or any other key) and a **shared webhook pipeline** (verify, translate, de-duplicate, then dispatch events). This is the "ports and adapters" idea: your code depends on a contract (the port), and each provider is one class that implements it (the adapter).

The package has no domain code and no concrete vendor. The contracts are defined by your application, or by a package you use.

## Why Laravel Integrations?

External providers tend to leak into business logic: a `match ($country)` here, a hard-coded SDK client there, a custom webhook controller for each vendor.

With this package, your code depends on a **capability contract**, such as `einvoice` or `payments`. Config and runtime context decide which provider serves it:

```php
Integrations::for('einvoice')->resolve(['country' => $invoice->country]);
```

To swap or add a provider, you change config only.

## Features

| Feature | Supported |
| --- | --- |
| Config-driven drivers (ports and adapters) | Yes |
| Context routing (by country, tenant, and so on) | Yes |
| Per-tenant driver overrides (from your database) | Yes |
| Shared inbound webhook pipeline | Yes |
| Canonical, provider-agnostic events | Yes |
| Webhook de-duplication (cache or database) | Yes |
| Pluggable credential storage | Yes |
| Strict resolution (`resolveStrict`) | Yes |
| Test fakes and driver-usage assertions | Yes |
| Long-lived workers (Octane, FrankenPHP, queue) | Yes |
| Concrete vendors and business logic | No (you own them) |
| UI | No |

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

## Upgrading

Version 1.2.0 changes webhook delivery to at least once and refuses a few configurations that were accepted before. Read the [1.2.0 entry in the CHANGELOG](https://github.com/vimatech-io/laravel-integrations/blob/main/CHANGELOG.md) before you upgrade from 1.1.x.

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

## Core concepts

| Concept | Description |
| --- | --- |
| **Capability** | A named contract that you own (for example `einvoice` or `payments`). This package never sees it. |
| **Driver** | An adapter that implements a capability. Marked with `Vimatech\Integrations\Contracts\Driver`. |
| **`IntegrationManager`** | Resolves a driver from config by capability and key, like `Illuminate\Support\Manager`. |
| **`ContextRouter`** | Resolves a driver by default or by a context array (`['country' => 'FR']`). |
| **`ResolvesTenantDriver`** | Optional contract: pick the driver per tenant from your database. |
| **`WebhookTranslator`** | Verifies an inbound request and turns it into canonical events. |
| **`CanonicalEvent`** | Provider-agnostic event base class with a stable idempotency key. |

## Building the adapter yourself

By default the package builds the adapter from its `class` entry. If you need to build it yourself, for example with a ready-made SDK client, register a factory:

```php
app(IntegrationManager::class)->extend('einvoice', 'chorus_pro', function (array $config) {
    return new ChorusProAdapter(ChorusClient::make($config['api_key']));
});
```

## Resolving and routing drivers

```php
use Vimatech\Integrations\Facades\Integrations;

// Explicit key
$driver = Integrations::driver('einvoice', 'sdi');

// Capability default
$driver = Integrations::driver('einvoice');

// Route by context, using the capability's `routing.by` key
$driver = Integrations::for('einvoice')->resolve(['country' => $invoice->country]);
```

`for($capability)->resolve($context)` tries these in order:

1. A bound [`ResolvesTenantDriver`](#per-tenant-overrides).
2. Static routing on the configured `routing.by` key.
3. The capability `default`.
4. If none matches, it throws `UnresolvableDriver`.

### Failing instead of falling back

Use `resolveStrict()` when you want an error, not the default driver, if the context does not match:

```php
Integrations::for('einvoice')->resolveStrict(['country' => 'DE']); // throws UnresolvableDriver
```

The router also has `default()`, `via('sdi')` and `key($context)`. `key()` returns the resolved driver key without building the driver.

## Per-tenant overrides

Bind a `ResolvesTenantDriver` to let your database decide. Return `null` to fall back to static routing:

```php
use Vimatech\Integrations\Contracts\ResolvesTenantDriver;

final class TenantDriverResolver implements ResolvesTenantDriver
{
    public function resolveDriverKey(string $capability, array $context): ?string
    {
        return Tenant::find($context['tenant'] ?? null)
            ?->integrationKey($capability);
    }
}

// In a service provider:
$this->app->bind(ResolvesTenantDriver::class, TenantDriverResolver::class);
```

Then pass the tenant in the context:

```php
Integrations::for('einvoice')->resolve(['tenant' => $tenant->id, 'country' => 'FR']);
```

## Webhooks

The package registers one inbound route:

```
POST {prefix}/{capability}/{driver?}
```

### Let a driver translate its webhooks

Make the adapter implement `WebhookTranslator`. `verify()` checks the request. `translate()` turns it into canonical events:

```php
use Illuminate\Http\Request;
use Vimatech\Integrations\Contracts\WebhookTranslator;

final class ChorusProAdapter implements EInvoiceNetwork, WebhookTranslator
{
    public function __construct(private array $config) {}

    public function verify(Request $request): bool
    {
        return hash_equals(
            $this->config['webhook_secret'],
            (string) $request->header('X-Signature'),
        );
    }

    public function translate(Request $request): iterable
    {
        foreach ($request->input('events', []) as $raw) {
            yield new InvoiceDelivered($raw['id']);
        }
    }
}
```

To use one translator for the whole capability, set `webhooks.translator` in config instead.

### Define your canonical events

Your application listens for these events. `idempotencyKey()` must return the same value every time the provider redelivers the same event:

```php
use Vimatech\Integrations\Webhooks\CanonicalEvent;

final class InvoiceDelivered extends CanonicalEvent
{
    public function __construct(public readonly string $invoiceId) {}

    public function idempotencyKey(): string
    {
        return "einvoice:delivered:{$this->invoiceId}";
    }
}
```

### What happens to a request

For each request, the pipeline:

1. Checks that webhooks are **enabled** for the capability. If not, `404`.
2. Finds a `WebhookTranslator`:
   - With a `webhooks.translator` configured, that class verifies every delivery and the `{driver}` segment is ignored.
   - Otherwise the segment must name a configured driver of the capability that implements `WebhookTranslator` and, when `webhooks.drivers` is set, is listed there. If not, `404`. Without a segment, the capability default is used.
3. Calls `verify($request)`. On failure it dispatches `WebhookRejected` and returns `403`.
4. Dispatches `WebhookReceived`.
5. Calls `translate($request)`. For each `CanonicalEvent`, it claims the idempotency key in the event key store, then dispatches the event through Laravel's event system.

### Restrict which drivers can receive webhooks

Set `webhooks.drivers` on every capability that has more than one driver.

Without a capability-level translator, the `{driver}` segment of the URL picks the driver that verifies the signature, so it picks the secret. Say a capability has a `live` and a `sandbox` driver. Anyone who holds the sandbox secret can post to `.../sandbox`, and your listeners get the same canonical events as from `live`. List the drivers that may receive webhooks:

```php
'webhooks' => [
    'enabled' => true,
    'drivers' => ['live'],   // every other driver answers 404, including the default if omitted
],
```

When `webhooks.drivers` is not set, every configured driver of the capability is accepted, as in earlier releases.

`DriverNotConfigured` is thrown in three cases:

- A key in the list is not a configured driver.
- The value is not a list of driver key strings.
- The capability also sets `webhooks.translator`.

### Know where an event came from

Each dispatched `CanonicalEvent` has `webhookCapability()` and `webhookDriver()`. The driver is the one whose verifier accepted the request. It is `null` when a capability-level translator handled the request, whatever the URL said.

A listener that must act only on production deliveries can check it, as long as each driver of the capability verifies its own webhooks:

```php
if ($event->webhookDriver() !== 'live') {
    return;
}
```

### Choose how long to remember events

`webhooks.event_ttl` is how long the package remembers an event key, in seconds. The default is `86400` (one day). A redelivery that arrives after that is processed again.

Set it longer than the retry window of every provider you receive from. Stripe, for one, retries for up to three days (`259200`).

It must be a positive integer. Anything else throws, because a key with no lifetime would make the cache store report every event as a duplicate.

### Choose where event keys are kept

`webhooks.event_store` picks the store. Use `cache` (the default) or `database`.

**The `cache` store** uses `Cache::add()`. That is safe only on a store where `add()` is atomic and shared by every server that receives webhooks: `redis`, `memcached`, `database` or `dynamodb`. Avoid the others:

- `file` is atomic on one server only, and reads a lock timeout as a duplicate.
- `failover` is not suitable: `add()` can land on a different store than the one that holds the key.
- `array` and `apc` have no atomic `add()` and are per process or per server.
- `null` keeps nothing, so every event would count as a duplicate. It is refused when the store is built.

**The `database` store** uses a unique index on the table named by `webhooks.event_table` (default `integration_webhook_events`). The published migration creates it. A key older than `event_ttl` counts as expired and is claimed again.

Expired rows are not deleted on their own. Schedule the prune command, or the table grows with every event you receive:

```php
// routes/console.php
use Illuminate\Support\Facades\Schedule;

Schedule::command('integrations:prune-webhook-events')->daily();
```

`integrations:prune-webhook-events` deletes the keys older than `event_ttl`, 1,000 rows per statement. It fails when the event store is not `database`. The published migration indexes `created_at` for it. A table created by an earlier release needs that index added: see the [CHANGELOG](https://github.com/vimatech-io/laravel-integrations/blob/main/CHANGELOG.md).

### Delivery is at least once

Make every listener of a canonical event idempotent, synchronous or queued. A provider's retry can run them again.

The package claims an event key as soon as it accepts the event. The key means *claimed*, not *processed*. If dispatching the event throws, the key is released and the request fails, so the provider's retry processes the event again. In a delivery with several events, only the one whose dispatch threw is released. The ones before it stay handled.

On the retry, **every synchronous listener of the event runs again**, not only the one that threw. If listener A credits an account and listener B then throws, the retry credits it twice.

Queued listeners (`ShouldQueue`) are pushed again on that retry too, whenever any synchronous listener of the event threw. The queue retries a queued listener's own failures for that listener alone, without failing the delivery.

#### Concurrent redelivery

While a first delivery holds the key, a concurrent redelivery of the same event gets `200 {"processed": 0}`. If the first delivery then fails and releases the key, the provider has already recorded a success for that redelivery. The event is processed again only when the provider retries the failed one.

#### Custom event key stores

A custom `EventKeyStore` releases keys only if it implements `ReleasableEventKeyStore`. Otherwise a failed event stays marked as seen and its retry is skipped.

## Credentials and secure storage

By default, credentials are read straight from config (`store => 'config'`). Set `store => 'encrypted'` to decrypt the keys listed in a driver's `encrypted` array with Laravel's encrypter:

```php
'drivers' => [
    'chorus_pro' => [
        'class'     => ChorusProAdapter::class,
        'api_key'   => env('CHORUS_PRO_KEY'),   // ciphertext at rest
        'encrypted' => ['api_key'],
    ],
],
```

Make the ciphertext with your application's encrypter, on a machine that has the production `APP_KEY`. Put the output in the environment variable:

```bash
php artisan tinker --execute="echo Crypt::encryptString('sk_live_...');"
```

Credentials are strings. Both `Crypt::encryptString()` and `encrypt()` of a string work. `encrypt()` of anything else (an integer, a boolean, an array) throws `UnreadableCredential`.

### When two forms look alike

The package cannot always tell `encryptString()` and `encrypt()` apart. It guesses from the clear text:

- If an `encryptString()` value looks like a serialized string, such as `s:4:"abcd";`, it is read as `abcd`.
- If it looks like a serialized non-string, such as `N;`, `b:1;` or `i:5;`, it is refused.

You will only meet this if a real secret has that exact shape.

### Rotating the key

The ciphertext is bound to `APP_KEY`. When you rotate the key, keep the old one in `APP_PREVIOUS_KEYS` until every credential is re-encrypted.

### What is refused

- A listed value that is Laravel ciphertext but cannot be decrypted (another `APP_KEY`, or an altered value) throws `UnreadableCredential` when the driver is resolved. It never reaches the adapter.
- A listed value that is not ciphertext is still used as it is, for compatibility. It raises an `E_USER_DEPRECATED` notice, logged through Laravel's `deprecations` channel when one is configured. Version 2.0 will refuse it.
- With `store => 'config'`, a listed value that is Laravel ciphertext throws `DriverNotConfigured` instead of reaching the adapter. Switch the store to `encrypted`.
- Plaintext values are untouched, so the same driver config works with `config` locally and `encrypted` in production.
- Both stores read `encrypted` as a list of keys or a single key name, and refuse anything else.

### Using another backend

To keep credentials in [`vimatech/laravel-secure-fields`](https://github.com/vimatech-io/laravel-secure-fields) or any other backend, bind your own `CredentialStore`. The package assumes no vendor:

```php
use Vimatech\Integrations\Contracts\CredentialStore;

$this->app->singleton(CredentialStore::class, SecureFieldsCredentialStore::class);
```

## The `integrations:list` command

```bash
php artisan integrations:list
```

Prints each configured capability with its drivers, default driver, routing map and webhook status.

## Testing your code with the fake

Swap the manager for a fake, then assert which drivers your code used:

```php
use Vimatech\Integrations\Facades\Integrations;

it('uses the SDI driver for Italian invoices', function () {
    $fake = Integrations::fake();

    app(InvoiceSender::class)->send($italianInvoice);

    $fake->assertDriverUsed('einvoice', 'sdi');
});
```

`Integrations::fake()` keeps the **real routing logic**, so context routing still picks the right key, and returns recording doubles. When you need real behaviour, pass your own fakes:

```php
$fake = Integrations::fake([
    'einvoice:sdi' => new FakeEInvoiceNetwork(),   // your double implementing the capability contract
]);
```

The fake offers `assertDriverUsed()`, `assertDriverNotUsed()`, `assertNothingUsed()` and `used()` for the raw record.

## Octane and FrankenPHP

In a long-lived process (Octane, FrankenPHP worker mode, a queue worker), the `IntegrationManager` and `DriverRegistry` singletons keep two things once resolved: the capabilities as read from config on first use, and every driver instance built from them, keyed by `capability:key`. Each adapter is built once and reused, which keeps workers fast. A later `config()->set()` is not seen until you call `forgetDrivers()`.

Three rules keep worker mode safe.

**1. Keep adapters stateless per request.** Read from the injected `$config`. Never store request state (the current user, the `Request`, a cart) on an adapter: it would leak into the next request or job.

**2. Queue your canonical-event listeners** (`ShouldQueue`). A slow listener then does not hold the provider's webhook request open, and the provider does not time out and retry it. Queued listeners are also pushed again on a retry, so they must be idempotent: see [Delivery is at least once](#delivery-is-at-least-once).

**3. Never share a driver key between credentials that differ per tenant.** The cache is keyed by `capability:key`, not by tenant, so tenant B would get the driver built with tenant A's credentials. There are two ways to avoid it.

The first is to give each credential set its own driver key and let a [`ResolvesTenantDriver`](#per-tenant-overrides) pick it. The cache stays correct and nothing needs flushing.

The second is to write the tenant's credentials into config at the start of **every** request or job, then call `forgetDrivers()` before you resolve anything:

```php
use Illuminate\Queue\Events\JobProcessing;
use Vimatech\Integrations\IntegrationManager;

Event::listen(JobProcessing::class, function (JobProcessing $event) {
    // set the tenant's credentials in config here, then:
    app(IntegrationManager::class)->forgetDrivers();
});
```

Under Octane, do the same from a `RequestReceived` listener. Skip it when credentials do not vary per tenant: it throws away the build cache.

#### What `forgetDrivers()` does

It drops the cached drivers and re-reads the capabilities from the current application's config (under Octane, the request's copy, even when the manager was resolved at boot). Factories registered with `extend()` are kept. What it read stays in effect until the next call, including for a later request or job that sets nothing. This is why you run it on every unit of work, not only those that change config.

### Config and route caching

The package reads `env()` only inside `config/integrations.php` and registers its route once, so it works with `config:cache` and `route:cache`.

## Configuration

`config/integrations.php`, shortened. The published file has the full comments:

```php
return [
    'credentials' => [
        'store' => env('INTEGRATIONS_CREDENTIAL_STORE', 'config'), // 'config' | 'encrypted'
    ],

    'webhooks' => [
        'prefix'      => env('INTEGRATIONS_WEBHOOK_PREFIX', 'integrations/webhooks'),
        'middleware'  => ['api'],
        'event_store' => env('INTEGRATIONS_WEBHOOK_STORE', 'cache'), // 'cache' | 'database'
        'cache_store' => env('INTEGRATIONS_WEBHOOK_CACHE_STORE'),    // null = default cache store
        'event_table' => 'integration_webhook_events',
        'event_ttl'   => 86400,
    ],

    'capabilities' => [
        'einvoice' => [
            'default' => env('EINVOICE_DRIVER', 'chorus_pro'),

            'routing' => [
                'by'  => 'country',                 // the context dimension to route on
                'map' => [
                    'FR' => 'chorus_pro',           // contextValue => driverKey
                    'IT' => 'sdi',
                ],
            ],

            'drivers' => [
                'chorus_pro' => [
                    'class'   => \App\Integrations\ChorusProAdapter::class,
                    'api_key' => env('CHORUS_PRO_KEY'),
                ],
                'sdi' => [
                    'class'   => \App\Integrations\SdiAdapter::class,
                    'api_key' => env('SDI_KEY'),
                ],
            ],

            'webhooks' => [
                'enabled'    => true,
                'translator' => null,               // null = use the driver if it is a WebhookTranslator
            ],
        ],
    ],
];
```

## Testing

```bash
composer test     # Pest + orchestra/testbench
composer format   # Laravel Pint
composer analyse  # PHPStan (level max) + Larastan
```

## Changelog

See [CHANGELOG](https://github.com/vimatech-io/laravel-integrations/blob/main/CHANGELOG.md).

## Contributing

Contributions are welcome. Run `composer test`, `composer analyse` and `composer format` before you open a pull request. See [CONTRIBUTING](https://github.com/vimatech-io/laravel-integrations/blob/main/CONTRIBUTING.md).

## Security

Do not open a public issue for a vulnerability. Follow the [security policy](https://github.com/vimatech-io/laravel-integrations/blob/main/SECURITY.md).

## License

MIT. See the [license file](https://github.com/vimatech-io/laravel-integrations/blob/main/LICENSE).

## Credits

Built and maintained by [Vimatech](https://vimatech.io).
Created by [Adel Zemzemi](https://adelzemzemi.com/?utm_source=github&utm_medium=package&utm_campaign=laravel-integrations), Senior Laravel Consultant for SaaS.
