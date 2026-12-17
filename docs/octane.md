# Octane, FrankenPHP and queue workers

What the package keeps between requests in a long-lived process, and the three rules that keep it safe.

In a long-lived process (Octane, FrankenPHP worker mode, a queue worker), the `IntegrationManager` and `DriverRegistry` singletons keep two things once resolved: the capabilities as read from config on first use, and every driver instance built from them, keyed by `capability:key`. Each adapter is built once and reused, which keeps workers fast. A later `config()->set()` is not seen until you call `forgetDrivers()`.

**1. Keep adapters stateless per request.** Read from the injected `$config`. Never store request state (the current user, the `Request`, a cart) on an adapter: it would leak into the next request or job.

**2. Queue your canonical-event listeners** (`ShouldQueue`). A slow listener then does not hold the provider's webhook request open, and the provider does not time out and retry it. Queued listeners are also pushed again on a retry, so they must be idempotent: see [Delivery is at least once](https://github.com/vimatech-io/laravel-integrations/blob/main/docs/webhook-delivery.md#delivery-is-at-least-once).

**3. Never share a driver key between credentials that differ per tenant.** The cache is keyed by `capability:key`, not by tenant, so tenant B would get the driver built with tenant A's credentials. There are two ways to avoid it.

The first is to give each credential set its own driver key and let a [`ResolvesTenantDriver`](https://github.com/vimatech-io/laravel-integrations/blob/main/docs/routing.md#per-tenant-overrides) pick it. The cache stays correct and nothing needs flushing.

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

## What `forgetDrivers()` does

It drops the cached drivers and re-reads the capabilities from the current application's config (under Octane, the request's copy, even when the manager was resolved at boot). Factories registered with `extend()` are kept. What it read stays in effect until the next call, including for a later request or job that sets nothing. This is why you run it on every unit of work, not only those that change config.

## Config and route caching

The package reads `env()` only inside `config/integrations.php` and registers its route once, so it works with `config:cache` and `route:cache`.
