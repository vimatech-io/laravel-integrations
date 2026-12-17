# Concepts

The building blocks of the package and how they fit together.

| Concept | Description |
| --- | --- |
| **Capability** | A named contract that you own (for example `einvoice` or `payments`). This package never sees it. |
| **Driver** | An adapter that implements a capability. Marked with `Vimatech\Integrations\Contracts\Driver`. |
| **`IntegrationManager`** | Resolves a driver from config by capability and key, like `Illuminate\Support\Manager`. |
| **`ContextRouter`** | Resolves a driver by default or by a context array (`['country' => 'FR']`). |
| **`ResolvesTenantDriver`** | Optional contract: pick the driver per tenant from your database. |
| **`WebhookTranslator`** | Verifies an inbound request and turns it into canonical events. |
| **`CanonicalEvent`** | Provider-agnostic event base class with a stable idempotency key. |

The package builds on Laravel's `Manager` and driver pattern. It adds context routing and a shared webhook pipeline. Your code depends on a contract (the port), and each provider is one class that implements it (the adapter).

## Building the adapter yourself

By default the package builds the adapter from its `class` entry. If you need to build it yourself, for example with a ready-made SDK client, register a factory:

```php
app(IntegrationManager::class)->extend('einvoice', 'chorus_pro', function (array $config) {
    return new ChorusProAdapter(ChorusClient::make($config['api_key']));
});
```

## The `integrations:list` command

```bash
php artisan integrations:list
```

Prints each configured capability with its drivers, default driver, routing map and webhook status.
