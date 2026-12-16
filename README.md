<a href="https://vimatech.io/open-source">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="https://vimatech.io/packages/header/laravel-integrations/dark.webp">
    <img alt="Laravel Integrations" src="https://vimatech.io/packages/header/laravel-integrations/light.webp">
  </picture>
</a>

# A ports and adapters foundation for external providers

[![CI](https://github.com/vimatech-io/laravel-integrations/actions/workflows/ci.yml/badge.svg)](https://github.com/vimatech-io/laravel-integrations/actions/workflows/ci.yml)
[![Latest Version on Packagist](https://img.shields.io/packagist/v/vimatech/laravel-integrations.svg)](https://packagist.org/packages/vimatech/laravel-integrations)
[![Total Downloads](https://img.shields.io/packagist/dt/vimatech/laravel-integrations.svg)](https://packagist.org/packages/vimatech/laravel-integrations)
[![License](https://img.shields.io/packagist/l/vimatech/laravel-integrations.svg)](https://packagist.org/packages/vimatech/laravel-integrations)

A config-driven **ports & adapters** seam: adding a provider means writing **one isolated adapter class and a config entry**, and you never touch
business logic, routing, or the webhook pipeline. It generalizes Laravel's own `Manager`/driver pattern
with **context routing** (route a capability to a driver by country, tenant, …) and a **normalized
inbound webhook pipeline** (verify → translate → de-duplicate → dispatch canonical events).

This package is intentionally **domain-free**: it ships no concrete vendor and no business logic. The
*capabilities* (what an adapter actually does) are contracts defined by **your** application or by
consumer packages.

## Why Laravel Integrations?

External providers leak into business logic in predictable ways: a `match ($country)` here, a
hard-coded SDK client there, bespoke webhook controllers everywhere. This package gives you a single,
boring seam:

```
Business logic ──▶ Integrations::for('einvoice')->resolve(['country' => $invoice->country])
                                   │
                   ┌───────────────┴───────────────┐
                   ▼                                ▼
            ChorusProAdapter                    SdiAdapter        ← swap/add via config only
```

Your business logic depends on a **capability contract**; the concrete provider is selected by
configuration and runtime context.

## Feature Matrix

| Feature | Supported |
|---|---|
| Config-driven drivers (ports & adapters) | ✅ |
| Context routing (by country, tenant, …) | ✅ |
| Per-tenant driver overrides (from your DB) | ✅ |
| Normalized inbound webhook pipeline | ✅ |
| Canonical, provider-agnostic events | ✅ |
| Webhook idempotency (cache or database) | ✅ |
| Pluggable credential storage | ✅ |
| Strict resolution (`resolveStrict`) | ✅ |
| Test fakes & driver-usage assertions | ✅ |
| Long-lived workers (Octane, FrankenPHP, queue), with documented state | ✅ |
| Concrete vendors / business logic | ❌ (you own them) |
| UI | ❌ |

## Requirements

- PHP 8.3+
- Laravel 12 or 13

## Installation

```bash
composer require vimatech/laravel-integrations
```

The service provider is auto-discovered. Publish the config (and, if you use the database idempotency
store, the migration):

```bash
php artisan vendor:publish --tag=integrations-config
php artisan vendor:publish --tag=integrations-migrations   # only for the "database" webhook store
```

## Core concepts

| Concept | Description |
| --- | --- |
| **Capability** | A named contract owned by a consumer (e.g. `einvoice`, `payments`). This package never sees it. |
| **Driver** | An adapter implementing a capability. Marked with `Vimatech\Integrations\Contracts\Driver`. |
| **`IntegrationManager`** | Resolves a driver by capability + key from config, à la `Illuminate\Support\Manager`. |
| **`ContextRouter`** | Resolves a driver by default or by a context array (`['country' => 'FR']`). |
| **`ResolvesTenantDriver`** | Optional contract to override the driver per tenant from your database. |
| **`WebhookTranslator`** | Verifies an inbound request and translates it into canonical events. |
| **`CanonicalEvent`** | Provider-agnostic event base class with a stable idempotency key. |

## Configuration

`config/integrations.php` (abbreviated, see the published file for full comments):

```php
return [
    'credentials' => [
        'store' => env('INTEGRATIONS_CREDENTIAL_STORE', 'config'), // 'config' | 'encrypted'
    ],

    'webhooks' => [
        'prefix'      => env('INTEGRATIONS_WEBHOOK_PREFIX', 'integrations/webhooks'),
        'middleware'  => ['api'],
        'event_store' => env('INTEGRATIONS_WEBHOOK_STORE', 'cache'), // 'cache' | 'database'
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

## Adding a driver

**1. Define the capability contract** (in your app or a consumer package). It extends the `Driver`
marker:

```php
use Vimatech\Integrations\Contracts\Driver;

interface EInvoiceNetwork extends Driver
{
    public function send(Invoice $invoice): string;
}
```

**2. Write the adapter.** Adapter constructors receive the resolved config array:

```php
final class ChorusProAdapter implements EInvoiceNetwork
{
    public function __construct(private array $config) {}

    public function send(Invoice $invoice): string
    {
        // talk to Chorus Pro using $this->config['api_key']
    }
}
```

**3. Register it in config** under the capability's `drivers` map. That's it: no business-logic
changes.

> Need bespoke construction (a pre-built SDK client, etc.)? Register a factory:
>
> ```php
> app(IntegrationManager::class)->extend('einvoice', 'chorus_pro', function (array $config) {
>     return new ChorusProAdapter(ChorusClient::make($config['api_key']));
> });
> ```

## Resolving & routing drivers

```php
use Vimatech\Integrations\Facades\Integrations;

// Explicit key
$driver = Integrations::driver('einvoice', 'sdi');

// Capability default
$driver = Integrations::driver('einvoice');

// Route by context: uses the capability's `routing.by` dimension
$driver = Integrations::for('einvoice')->resolve(['country' => $invoice->country]);
```

Context resolution order for `for($capability)->resolve($context)`:

1. A bound [`ResolvesTenantDriver`](#per-tenant-overrides) (per-tenant override).
2. Static routing on the configured `routing.by` dimension.
3. The capability `default`.
4. Otherwise `UnresolvableDriver` is thrown.

Need to **fail instead of falling back** to the default when context doesn't match? Use
`resolveStrict()`:

```php
Integrations::for('einvoice')->resolveStrict(['country' => 'DE']); // throws UnresolvableDriver
```

Other router methods: `default()`, `via('sdi')`, and `key($context)` (returns the resolved driver key
without instantiating).

## Per-tenant overrides

Bind an implementation of `ResolvesTenantDriver` to let the database decide. Return `null` to defer to
static routing:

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

```php
Integrations::for('einvoice')->resolve(['tenant' => $tenant->id, 'country' => 'FR']);
```

## Webhooks

A single generic inbound route is registered:

```
POST {prefix}/{capability}/{driver?}
```

For each request, the pipeline:

1. Checks that webhooks are **enabled** for the capability (else `404`).
2. Resolves a `WebhookTranslator`. With a configured `webhooks.translator`, that class verifies every
   delivery and the `{driver}` segment is ignored. Otherwise the segment, when present, must name a
   configured driver of the capability that implements `WebhookTranslator`, listed in `webhooks.drivers`
   when that list is set, else `404`; that driver (the capability default when the segment is omitted)
   is the translator.
3. Calls `verify($request)`. On failure it dispatches `WebhookRejected` and returns `403`.
4. Dispatches `WebhookReceived`.
5. Calls `translate($request)` and, for each `CanonicalEvent`, enforces **idempotency** via the event
   key store before dispatching it through Laravel's event system.

**The URL chooses the verifier.** Without a capability-level translator, the `{driver}` segment selects
which driver verifies the signature, so with its secret. If a capability has more than one driver,
for example `live` and `sandbox`, anyone holding the sandbox secret can post to `.../sandbox` and your
listeners receive the same canonical events as from `live`. List the drivers that may receive
webhooks:

```php
'webhooks' => [
    'enabled' => true,
    'drivers' => ['live'],   // every other driver answers 404, including the default if omitted
],
```

When `webhooks.drivers` is not set, every configured driver of the capability is accepted, as in
earlier releases. A key in the list that is not a configured driver, a value that is not a list of
driver key strings, or a list set on a capability that also configures `webhooks.translator`, throws
`DriverNotConfigured`.

Every dispatched `CanonicalEvent` also says where it came from: `webhookCapability()` and
`webhookDriver()` (the driver whose verifier accepted it, or `null` when a capability-level translator
handled it, whatever the URL said). A listener that must only act on production deliveries can check
it, provided the capability lets each driver verify its own webhooks:

```php
if ($event->webhookDriver() !== 'live') {
    return;
}
```

Make a driver translate its own webhooks:

```php
use Illuminate\Http\Request;
use Vimatech\Integrations\Contracts\Driver;
use Vimatech\Integrations\Contracts\WebhookTranslator;
use Vimatech\Integrations\Webhooks\CanonicalEvent;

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

Define canonical events your application listens for. The `idempotencyKey()` must be **stable** across
redeliveries:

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

**`webhooks.event_ttl`** is how long a processed event key is remembered, in seconds (default `86400`,
one day). A redelivery that arrives after it expires is processed again, so set it longer than the
retry window of every provider you receive from: Stripe, for one, retries for up to three days
(`259200`). It must be a positive integer; anything else throws, because a key with no lifetime would
make the cache store report every event as a duplicate.

**Idempotency store** is configurable via `webhooks.event_store`:

- `cache` (default): uses `Cache::add()`, which is only safe on a store that implements it atomically
  and is shared by every server receiving webhooks: `redis`, `memcached`, `database` or `dynamodb`.
  `file` is atomic on one server only, and reads a lock timeout as a duplicate. A `failover` store is
  not suitable: `add()` can land on a different store than the one that holds the key. `array` and `apc` have
  no atomic `add()` and are per process or per server. `null` keeps nothing, so every event would be
  reported as a duplicate: it is refused when the store is built.
- `database`: uses a unique index on the table named by `webhooks.event_table` (default
  `integration_webhook_events`), which the published migration creates. A key older
  than `event_ttl` counts as expired and is claimed again. Expired rows are not deleted on their own:
  schedule the prune command, or the table grows with every event you receive.

```php
// routes/console.php
use Illuminate\Support\Facades\Schedule;

Schedule::command('integrations:prune-webhook-events')->daily();
```

`integrations:prune-webhook-events` deletes the keys older than `event_ttl`, 1,000 rows per statement,
and fails when the event store is not `database`. The published migration indexes `created_at` for it;
a table created by an earlier release needs that index added (see the CHANGELOG).

> **Idempotency is claimed before dispatch and given back on failure.** An event
> key is marked as *claimed*, not *processed*, as soon as it is accepted. If
> dispatching it throws, the key is released and the request fails, so the
> provider's retry processes the event again. In a delivery carrying several
> events, only the one whose dispatch threw is released; the ones before it stay
> handled.
>
> While a first delivery holds the key, a concurrent redelivery of the same event
> is answered `200 {"processed": 0}`. If the first then fails and releases the
> key, the provider has already recorded a success for that redelivery, and the
> event is processed again only when the provider retries the failed one.
>
> A custom `EventKeyStore` gets this only if it implements
> `ReleasableEventKeyStore`; otherwise a failed event stays marked as seen and
> its retry is skipped.
>
> On that retry **every synchronous listener of the event runs again**, not only
> the one that threw. If listener A credits an account and listener B then
> throws, the retry credits it twice. Synchronous listeners must be idempotent.
>
> Queued listeners (`ShouldQueue`) are pushed again on that retry too, whenever
> any synchronous listener of the event threw, so they must be idempotent as
> well. Their own failures are retried by the queue, for that listener alone,
> without failing the delivery.

## Credentials & secure storage

By default credentials are read straight from config (`store => 'config'`). Set
`store => 'encrypted'` to decrypt the keys listed in a driver's `encrypted` array using Laravel's
encrypter:

```php
'drivers' => [
    'chorus_pro' => [
        'class'     => ChorusProAdapter::class,
        'api_key'   => env('CHORUS_PRO_KEY'),   // ciphertext at rest
        'encrypted' => ['api_key'],
    ],
],
```

Produce the ciphertext with the application's encrypter, on a machine that has the production
`APP_KEY`, and put the output in the environment variable:

```bash
php artisan tinker --execute="echo Crypt::encryptString('sk_live_...');"
```

Both `Crypt::encryptString()` and `encrypt()` of a string are accepted. `encrypt()` of anything else
(an integer, a boolean, an array) throws `UnreadableCredential`: credentials are strings. The two forms
cannot always be told apart: a value encrypted with `encryptString()` whose clear text looks like a
serialized string, such as `s:4:"abcd";`, is read as `abcd`, and one whose clear text looks like a
serialized non-string, such as `N;`, `b:1;` or `i:5;`, is refused. The ciphertext is bound to
`APP_KEY`: when you rotate it, keep the old key in `APP_PREVIOUS_KEYS` until every credential has been
re-encrypted.

A listed value that is Laravel ciphertext but cannot be decrypted (another `APP_KEY`, altered value)
throws `UnreadableCredential` when the driver is resolved; it is never handed to the adapter. A listed
value that is not ciphertext at all is still used as-is, for compatibility, and raises an
`E_USER_DEPRECATED` notice (logged through Laravel's `deprecations` channel when one is configured);
version 2.0 will refuse it.

With `store => 'config'`, a listed value that is Laravel ciphertext throws `DriverNotConfigured`
instead of reaching the adapter: switch the store to `encrypted`. Plaintext values are untouched, so the
same driver config works with `config` locally and `encrypted` in production. Both stores read
`encrypted` as a list of keys or a single key name, and refuse anything else.

To store credentials with [`vimatech/laravel-secure-fields`](https://github.com/vimatech-io/laravel-secure-fields) or any
other backend, bind your own `CredentialStore`. The package never assumes a vendor:

```php
use Vimatech\Integrations\Contracts\CredentialStore;

$this->app->singleton(CredentialStore::class, SecureFieldsCredentialStore::class);
```

## The `integrations:list` command

```bash
php artisan integrations:list
```

Prints every configured capability with its drivers, default, routing map and webhook status.

## Testing

Swap the manager for a fake and assert which drivers your code used:

```php
use Vimatech\Integrations\Facades\Integrations;

it('uses the SDI driver for Italian invoices', function () {
    $fake = Integrations::fake();

    app(InvoiceSender::class)->send($italianInvoice);

    $fake->assertDriverUsed('einvoice', 'sdi');
});
```

`Integrations::fake()` keeps the **real routing logic** (so context routing still resolves to the right
key) while returning recording doubles. Provide your own capability fakes when you need behaviour:

```php
$fake = Integrations::fake([
    'einvoice:sdi' => new FakeEInvoiceNetwork(),   // your double implementing the capability contract
]);
```

Available assertions on the fake: `assertDriverUsed()`, `assertDriverNotUsed()`, `assertNothingUsed()`,
and `used()` for the raw record.

## Octane & FrankenPHP

In a long-lived process (Octane, FrankenPHP worker mode, a queue worker), the `IntegrationManager`
and `DriverRegistry` singletons keep two things once resolved: the capabilities as read from config on
first use, and every driver instance built from them, keyed by `capability:key`. Each adapter is built
once and reused, which is what makes workers fast, and a `config()->set()` made later is not seen until
you call `forgetDrivers()`.

Three rules keep it safe in worker mode:

1. **Keep adapters stateless per request.** Read from the injected `$config`; never store request-bound
   state (the current user, the `Request`, a cart) on an adapter, or it will leak into the next request
   or job.

2. **Queue your canonical-event listeners** (`ShouldQueue`), see the
   [webhook idempotency note](#webhooks).

3. **Credentials that differ per tenant never share a driver key.** The cache is keyed by
   `capability:key`, not by tenant, so a driver built with tenant A's credentials is what tenant B gets
   next. Two supported paths:

   - Give each credential set its own driver key and let a
     [`ResolvesTenantDriver`](#per-tenant-overrides) pick it. The cache stays correct and nothing needs
     flushing.
   - Or write the tenant's credentials into config at the start of **every** request or job, then call
     `forgetDrivers()` before resolving anything. It drops the cached drivers and re-reads the
     capabilities from the configuration of the current application (under Octane, the request's
     copy, even when the manager was resolved at boot); factories registered with `extend()` are kept.
     What it read stays in effect until the next call, including for a later request or job that sets
     nothing, so run it on every unit of work, not only those that change config.

```php
use Illuminate\Queue\Events\JobProcessing;
use Vimatech\Integrations\IntegrationManager;

Event::listen(JobProcessing::class, function (JobProcessing $event) {
    // set the tenant's credentials in config here, then:
    app(IntegrationManager::class)->forgetDrivers();
});
```

Under Octane, do the same from a `RequestReceived` listener. Leave it off when credentials do not vary
per tenant: it discards the build cache.

`env()` is only ever read inside `config/integrations.php`, and routes are registered once, so the
package is fully compatible with `config:cache` and `route:cache`.

## Quality

```bash
composer test     # Pest + orchestra/testbench
composer format   # Laravel Pint
composer analyse  # PHPStan (level max) + Larastan
```

## Contributing

Contributions are welcome.

Please ensure:
- Tests pass (`composer test`)
- PHPStan passes (`composer analyse`)
- Code style is formatted with Pint (`composer format`)

Please see [CONTRIBUTING](CONTRIBUTING.md) for details.

## Security Vulnerabilities

Please review our [Security Policy](SECURITY.md) for reporting vulnerabilities.

## License

The MIT License (MIT). Please see the [License File](LICENSE) for more information.

## Credits

Built and maintained by [Vimatech](https://vimatech.io).
Created by [Adel Zemzemi](https://adelzemzemi.com/?utm_source=github&utm_medium=package&utm_campaign=laravel-integrations), Laravel SaaS architect.
