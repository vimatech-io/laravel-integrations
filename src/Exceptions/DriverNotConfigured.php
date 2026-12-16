<?php

declare(strict_types=1);

namespace Vimatech\Integrations\Exceptions;

use Vimatech\Integrations\Contracts\Driver;

/**
 * Thrown when a capability, driver key or driver class is missing or invalid in
 * the configuration.
 */
final class DriverNotConfigured extends IntegrationException
{
    public static function capability(string $capability): self
    {
        return new self("Integration capability [{$capability}] is not configured.");
    }

    public static function driver(string $capability, string $key): self
    {
        return new self("Driver [{$key}] is not configured for capability [{$capability}].");
    }

    public static function webhookDriver(string $capability, string $key): self
    {
        return new self(
            "Capability [{$capability}] lists [{$key}] under webhooks.drivers, but no driver [{$key}] is configured."
        );
    }

    public static function webhookDriversWithTranslator(string $capability): self
    {
        return new self(
            "Capability [{$capability}] sets webhooks.drivers and a webhooks.translator. The translator verifies "
            .'every delivery, so the list would restrict nothing: remove one of the two.'
        );
    }

    public static function webhookDriversNotAList(string $capability): self
    {
        return new self("Capability [{$capability}] webhooks.drivers must be a list of driver keys.");
    }

    public static function ciphertextWithConfigStore(string $key): self
    {
        return new self(
            "Credential [{$key}] is listed under 'encrypted' and holds Laravel ciphertext, but "
            .'integrations.credentials.store is "config", which would hand the ciphertext to the adapter. '
            .'Set the store to "encrypted".'
        );
    }

    public static function encryptedKeys(string $given): self
    {
        return new self(
            "A driver's 'encrypted' entry must be a credential key name or a list of key names, {$given} given. "
            .'Ignoring it would hand the listed credentials to the adapter undecrypted.'
        );
    }

    public static function noDefault(string $capability): self
    {
        return new self("Capability [{$capability}] has no default driver and none was given.");
    }

    public static function missingClass(string $capability, string $key): self
    {
        return new self("Driver [{$key}] for capability [{$capability}] has no 'class' defined.");
    }

    public static function notADriver(string $capability, string $key, string $class): self
    {
        return new self(
            "Driver [{$key}] for capability [{$capability}] resolved to [{$class}], "
            .'which does not implement '.Driver::class.'.'
        );
    }
}
