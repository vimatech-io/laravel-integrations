# Routing and per-tenant drivers

How to pick a driver by key, by context or by tenant.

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

## Failing instead of falling back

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
