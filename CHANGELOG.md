# Changelog

All notable changes to `vimatech/laravel-integrations` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/), and this project
adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- `integrations:prune-webhook-events` deletes webhook event keys older than `event_ttl` from the `database` store, 1,000 rows per statement so a large backlog does not hold one long delete over the table. Schedule it if you use that store; it fails when the store is `cache`. The published migration now indexes `created_at`, which the prune and the expiry check filter on; see Upgrading for an existing table.
- `webhooks.drivers` on a capability lists the drivers the `{driver}` URL segment may select. The segment chooses which driver verifies the signature, so on a capability with a `live` and a `sandbox` driver, an event signed with the sandbox secret was accepted and dispatched to the same listeners as a live one. With the list set, any other driver answers `404`, including the default when the segment is omitted. A key in the list that is not a configured driver, a value that is not a list of driver key strings, or a list on a capability that also configures `webhooks.translator`, throws `DriverNotConfigured`. Unset, every configured driver is accepted as before.
- `CanonicalEvent::webhookCapability()` and `CanonicalEvent::webhookDriver()` tell a listener which capability and which driver an event was received through (`null` driver for a capability-level translator, whatever the URL segment). The pipeline records them once; a second `receivedThrough()` call throws a `LogicException`. They survive serialization, including through `SerializesModels`, so a queued listener sees them too.
- `Contracts\ReleasableEventKeyStore`: an `EventKeyStore` that can give a claimed key back with `release()`. The webhook controller releases the key of an event whose dispatch throws, so the provider's retry processes it. Both shipped stores implement it.

### Removed

- Laravel 11 support. Laravel 11 stopped receiving security fixes on 12 March 2026, and advisories published for the framework on 9 December 2026 cover every 11.x release with no fix to come: Composer 2.11 refuses to install any of them unless advisory blocking is turned off. An application on Laravel 11 resolves to the last release that declared it.

### Fixed

- Every webhook URL that cannot be served (capability unknown or without webhooks, driver unknown, not listed in `webhooks.drivers`, or not a translator) answers the same `404` with no message. The messages named the capability and driver, and Laravel returns an HTTP exception's message in a JSON response even with debug off, so a caller could enumerate the configuration, including drivers the list hides.
- A `{driver}` URL segment that names no configured driver, or a driver that does not implement `WebhookTranslator`, answers `404` when the drivers verify their own webhooks; both answered `500`, which anyone could trigger. A capability whose default driver is not a translator still fails with `IntegrationException` when the segment is omitted, since that is the application's configuration. Point the provider at a configured driver key, or drop the segment.
- **Behaviour change.** With a capability-level `webhooks.translator`, the `{driver}` segment is ignored and `WebhookReceived::$driver` and `WebhookRejected::$driver` are `null`. They carried the segment as typed by the caller, although the translator, not that driver, had verified the request, so a listener trusting the value could be steered by whoever chose the URL. URLs with a segment keep being accepted.
- **Behaviour change: canonical events are now delivered at least once; they were at most once.** An event whose dispatch throws is no longer lost. Its idempotency key was claimed before dispatch and kept when a listener failed, so the request failed, the provider retried, and the retry was answered `200 {"processed": 0}`: the event was never handled and the provider recorded it as delivered. The key is now released before the exception propagates, and the retry processes the event. On that retry every synchronous listener of the event runs again, including those that succeeded before the one that threw: if listener A credits an account and listener B then throws, the retry credits it a second time. Synchronous listeners must be idempotent. Queued listeners are pushed again on that retry as well whenever any synchronous listener of the event threw, so they must be idempotent too. If releasing the key fails as well, the listener's exception is still the one thrown and the release failure is reported through the exception handler; that event's retry is then skipped. Both shipped stores implement the new `Contracts\ReleasableEventKeyStore`. A custom `EventKeyStore` keeps the old behaviour until it implements that interface.
- **Behaviour change.** `webhooks.event_ttl` must be a positive integer (a digit string from `env()` is accepted). A value of `0` or below made the cache store refuse every key, so every event was answered `200 {"processed": 0}` and silently dropped; a non-numeric value silently became one day. Both now throw an `InvalidArgumentException` naming the key. An application with a valid value is unaffected.
- `webhooks.event_ttl` had no effect with the `database` event store: a key was remembered forever and the table grew with every event. A key older than `event_ttl` is now treated as expired and claimed again, consistent with the `cache` store. A claim that loses a deadlock or serialization conflict (SQLSTATE 40001, as MySQL raises when concurrent redeliveries reclaim the same expired key) is retried up to three times, then the database error is thrown; it is never read as a duplicate. When the claim runs inside an open transaction (a test wrapping each case in one, a delivery handled inside a transaction), the insert takes a savepoint, so on PostgreSQL a duplicate no longer aborts the surrounding transaction and fails the next statement.
- The webhook events migration creates the table named by `webhooks.event_table` instead of always `integration_webhook_events`. Setting another name used to make the store write to a table the migration never created. A migration you have already published keeps the name written in it: nothing to do unless you changed `event_table`, in which case your published copy must already create that table.
- **Behaviour change.** The `config` credential store refuses a value listed under a driver's `encrypted` array when that value is Laravel ciphertext, instead of handing the ciphertext to the adapter. It throws `DriverNotConfigured`, which tells you to set `credentials.store` to `encrypted`. Plaintext values listed there are still passed through, so a config shared between a local `config` store and a production `encrypted` store keeps working.
- The `encrypted` credential store accepts the output of `Crypt::encryptString()`. It decrypted with unserialization on, so such a value crashed with an `unserialize()` `ErrorException`; only `encrypt()` worked. Both forms are now read. A value `encrypt()` made from a non-string (integer, boolean, array) throws `UnreadableCredential`; it used to reach the adapter as the original type. So does an `encryptString()` value whose clear text looks like a serialized non-string (`N;`, `b:1;`, `i:5;`).
- **Behaviour change.** The `encrypted` credential store no longer hands undecryptable ciphertext to the adapter. A value encrypted with another `APP_KEY`, or altered, was passed through as if it were the credential, so the adapter called the provider with ciphertext as its API key. It now throws `UnreadableCredential` naming the config key (never the value). If you rotated `APP_KEY` without re-encrypting, add the old key to `APP_PREVIOUS_KEYS`.
- **Behaviour change.** `forgetDrivers()` re-reads the capabilities from config. It only dropped the cached driver instances, while the registry kept the configuration read on first use for the life of the process, so credentials or drivers changed at runtime (per tenant, in a queue worker or an Octane worker) were ignored even after the call. It reads the configuration of the current application (`Container::getInstance()`), so under Octane a manager resolved at boot sees the request's configuration rather than the boot one. Factories registered with `extend()` are kept. A manager constructed by hand with its own `DriverRegistry` uses the container's registry after the call. The README now states what the singletons keep across requests and jobs, and the two supported ways to use per-tenant credentials.
- `UnresolvableDriver` names the context keys instead of JSON-encoding the whole context into its message. A `NAN` or `INF` value made the encoding throw a `JsonException` in place of the routing error, and an Eloquent model in the context was copied attribute by attribute into the message, and from there into the logs. Only code matching on the message text is affected.
- **Behaviour change.** A driver's `encrypted` entry must be a credential key name or a list of key names; anything else (`true`, an integer, an associative array) throws `DriverNotConfigured` with both stores. The `config` store ignored such a value, so the ciphertext check never ran. An application whose `encrypted` entries are key names is unaffected. A single key name (`'encrypted' => 'api_key'`) is accepted by both stores; the `encrypted` store failed on it with an `ErrorException`.
- **Behaviour change.** A `null` cache store configured for webhook idempotency is refused when the event store is built. It keeps nothing, so `Cache::add()` failed for every key and every event was answered `200 {"processed": 0}` and dropped. The README now names the cache stores whose `add()` is atomic and shared.

### Deprecated

- A value listed under a driver's `encrypted` array that is not Laravel ciphertext is still used in clear by the `encrypted` store, but now raises an `E_USER_DEPRECATED` notice naming the key. Version 2.0 will refuse it: encrypt the value, or remove its key from `encrypted`.

### Changed

- `composer.json`: the package `homepage` now points to `https://vimatech.io/open-source/`, and the author entry carries a `homepage` (`https://adelzemzemi.com/`). Packagist metadata only, no code change.
- `composer.json` requires `laravel/framework` instead of separate `illuminate/*` components. The package uses `Illuminate\Foundation\Events\Dispatchable` and helpers such as `config()`, `now()`, `encrypt()` and `resolve()`, which only the framework ships. A Laravel application already has it, so nothing changes there; a project with only `illuminate/*` components could install the package and then fail at runtime, and is now refused at install.

### Upgrading

Before upgrading, check each point that applies to you:

- **Make every canonical-event listener idempotent, synchronous and queued.** 1.1.1 documented that a redelivery was skipped even if a listener failed (at most once). An event whose dispatch throws is now processed again on the provider's retry (at least once), and every listener of that event runs again, including those that had succeeded and the queued ones.
- **Implement `Contracts\ReleasableEventKeyStore` on a custom `EventKeyStore`**, or a failed event stays claimed and its retry is still skipped.
- **`webhooks.event_ttl` must be a positive integer**, and **`webhooks.cache_store` must not be a `null` cache store**; both are refused now. Set the TTL longer than your providers' retry window.
- **With the `database` event store, schedule `integrations:prune-webhook-events`**, and add the `created_at` index below.
- **Set `webhooks.drivers` on every capability with more than one driver** that verifies its own webhooks. Without it, any configured driver can be selected from the URL, so a sandbox secret can sign events your live listeners receive.
- **A driver's `encrypted` entry must be a key name or a list of key names**, and ciphertext under the `config` store is refused.

- **Index `created_at` on an existing webhook events table.** Installations that published the migration before this release have no index on `created_at`, so pruning scans the whole table. This release ships no migration that alters your table; add one in your application:

  ```php
  Schema::table('integration_webhook_events', function (Blueprint $table) {
      $table->index('created_at');
  });
  ```

  Use your `webhooks.event_table` name if you changed it. Do not re-publish the package migration to get the index: it would create the table a second time.

## [1.1.1] - 2026-10-05

### Changed

- `integrations:list` prints `default: none` for a capability with no default driver, instead of a dash. Only scripts parsing the command output are affected.

## [1.1.0] - 2026-09-01

### Fixed

- The database idempotency store no longer reads every database failure as "this event was already handled". It caught `QueryException` unconditionally and returned false, which the webhook controller treats as a duplicate and skips; a missing table, a closed connection or a denied permission therefore produced `HTTP 200 {"processed": 0}`. The provider recorded a successful delivery and never redelivered, so the events were lost with nothing raised anywhere. Only an integrity constraint violation (SQLSTATE class 23, the unique index doing its job) now counts as a duplicate; anything else is re-thrown so the delivery fails and the provider retries.

### Changed

- **Behaviour change.** An unrecognised `credentials.store` or `webhooks.event_store` is refused instead of silently selecting the weaker option. `credentials.store` fell through to the plaintext store, so a typo such as `encryped` read every credential in clear while the operator believed encryption was on; `webhooks.event_store` fell through from the durable database store to the cache store. Both now name the valid values and say what falling back would have cost. An application whose configuration is already correct is unaffected. An application with an unrecognised value in either key, which used to boot on the weaker store, now throws: correct the value before upgrading.

- The webhook events migration is published with `publishesMigrations()`, so the date in its filename is replaced with the time you publish it. It shipped as `0001_01_01_000000`, which sorts ahead of every migration an application can write and forced the package's table to be created first in the run order. Keeping a date in the filename is what makes the substitution possible: the framework replaces an existing date pattern and never adds a missing one, so a date-less filename would opt out of the mechanism rather than into it.

  This depends on `migrations.update_date_on_publish` being present in your `config/database.php`. Applications upgraded from Laravel 10 may not have that key, and without it the original date is kept.

### Upgrading

**Do not re-publish the migration if you have already run it.** Publishing again writes a second file, dated at the time you publish, that creates a table you already have; `migrate` then fails on it. Only publish on an installation that has never published it. Nothing changes for an installation that upgrades without re-publishing.

## [1.0.1] - 2026-06-26

### Changed

- Restructure README to match package conventions (Feature Matrix, named Why section, removed redundant Complete Example).
- Add `.gitattributes` (`export-ignore`) and Packagist badges.

## [1.0.0] - 2026-06-26

### Added

- `IntegrationManager`: resolves drivers by capability + config key, with a custom-factory `extend()`
  hook and instance caching.
- `DriverRegistry`: read-only access to the configured capabilities, drivers, routing and webhook
  settings.
- `ContextRouter` (`Integrations::for($capability)`): resolves a driver by default or by context
  array, with `resolve()`, `resolveStrict()`, `default()`, `via()` and `key()`.
- `ResolvesTenantDriver` contract for per-tenant driver overrides from the database.
- Generic inbound webhook pipeline: `WebhookTranslator` contract, signature verification, canonical
  event translation, idempotency via `EventKeyStore` (cache or database) and dispatch of
  `WebhookReceived` / `WebhookRejected` events plus translated `CanonicalEvent`s.
- Credential resolution via `CredentialStore` (`ConfigCredentialStore`, `EncryptedCredentialStore`),
  with an extension point for `vimatech/laravel-secure-fields`.
- `Integrations` facade with `driver()`, `for()`, `capabilities()`, `registry()`, `extend()` and
  `fake()`.
- `IntegrationsFake` test double with `assertDriverUsed()`, `assertDriverNotUsed()`,
  `assertNothingUsed()` and `used()`.
- `integrations:list` Artisan command.
- Publishable config and migration.

[Unreleased]: https://github.com/vimatech-io/laravel-integrations/compare/v1.1.1...HEAD
[1.1.1]: https://github.com/vimatech-io/laravel-integrations/compare/v1.1.0...v1.1.1
[1.1.0]: https://github.com/vimatech-io/laravel-integrations/compare/v1.0.1...v1.1.0
[1.0.1]: https://github.com/vimatech-io/laravel-integrations/compare/v1.0.0...v1.0.1
[1.0.0]: https://github.com/vimatech-io/laravel-integrations/releases/tag/v1.0.0
