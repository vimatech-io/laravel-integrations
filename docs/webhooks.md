# Webhooks

How the inbound webhook route verifies, translates and dispatches provider events.

The package registers one inbound route:

```
POST {prefix}/{capability}/{driver?}
```

## Let a driver translate its webhooks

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

## Define your canonical events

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

## What happens to a request

For each request, the pipeline:

1. Checks that webhooks are **enabled** for the capability. If not, `404`.
2. Finds a `WebhookTranslator`:
   - With a `webhooks.translator` configured, that class verifies every delivery and the `{driver}` segment is ignored.
   - Otherwise the segment must name a configured driver of the capability that implements `WebhookTranslator` and, when `webhooks.drivers` is set, is listed there. If not, `404`. Without a segment, the capability default is used.
3. Calls `verify($request)`. On failure it dispatches `WebhookRejected` and returns `403`.
4. Dispatches `WebhookReceived`.
5. Calls `translate($request)`. For each `CanonicalEvent`, it claims the idempotency key in the event key store, then dispatches the event through Laravel's event system.

## Restrict which drivers can receive webhooks

Set `webhooks.drivers` on every capability that has more than one driver.

Without a capability-level translator, the `{driver}` segment of the URL picks the driver that verifies the signature, so it picks the secret. Say a capability has a `live` and a `sandbox` driver. Anyone who holds the sandbox secret can post to `.../sandbox`, and your listeners get the same canonical events as from `live`. List the drivers that may receive webhooks:

```php
'webhooks' => [
    'enabled' => true,
    'drivers' => ['live'],   // every other driver answers 404, including the default if omitted
],
```

When `webhooks.drivers` is not set, every configured driver of the capability is accepted.

`DriverNotConfigured` is thrown in three cases:

- A key in the list is not a configured driver.
- The value is not a list of driver key strings.
- The capability also sets `webhooks.translator`.

## Know where an event came from

Each dispatched `CanonicalEvent` has `webhookCapability()` and `webhookDriver()`. The driver is the one whose verifier accepted the request. It is `null` when a capability-level translator handled the request, whatever the URL said.

A listener that must act only on production deliveries can check it, as long as each driver of the capability verifies its own webhooks:

```php
if ($event->webhookDriver() !== 'live') {
    return;
}
```

See also [event storage and retries](https://github.com/vimatech-io/laravel-integrations/blob/main/docs/webhook-delivery.md).
