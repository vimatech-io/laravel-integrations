# Webhook delivery, retries and event storage

How long event keys are kept, where they are stored, and what happens when a listener fails.

## Choose how long to remember events

`webhooks.event_ttl` is how long the package remembers an event key, in seconds. The default is `86400` (one day). A redelivery that arrives after that is processed again.

Set it longer than the retry window of every provider you receive from. Stripe, for one, retries for up to three days (`259200`).

It must be a positive integer. Anything else throws, because a key with no lifetime would make the cache store report every event as a duplicate.

## Choose where event keys are kept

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

`integrations:prune-webhook-events` deletes the keys older than `event_ttl`, 1,000 rows per statement. It fails when the event store is not `database`. The published migration indexes `created_at` for it.

## Delivery is at least once

Make every listener of a canonical event idempotent, synchronous or queued. A provider's retry can run them again.

The package claims an event key as soon as it accepts the event. The key means *claimed*, not *processed*. If dispatching the event throws, the key is released and the request fails, so the provider's retry processes the event again. In a delivery with several events, only the one whose dispatch threw is released. The ones before it stay handled.

On the retry, **every synchronous listener of the event runs again**, not only the one that threw. If listener A credits an account and listener B then throws, the retry credits it twice.

Queued listeners (`ShouldQueue`) are pushed again on that retry too, whenever any synchronous listener of the event threw. The queue retries a queued listener's own failures for that listener alone, without failing the delivery.

### Concurrent redelivery

While a first delivery holds the key, a concurrent redelivery of the same event gets `200 {"processed": 0}`. If the first delivery then fails and releases the key, the provider has already recorded a success for that redelivery. The event is processed again only when the provider retries the failed one.

### Custom event key stores

A custom `EventKeyStore` releases keys only if it implements `ReleasableEventKeyStore`. Otherwise a failed event stays marked as seen and its retry is skipped.
