<?php

declare(strict_types=1);

namespace Vimatech\Integrations\Credentials;

use Vimatech\Integrations\Contracts\CredentialStore;
use Vimatech\Integrations\Exceptions\UnreadableCredential;

/**
 * Default store: returns credentials exactly as configured (typically read from
 * environment variables in the config file).
 */
final class ConfigCredentialStore implements CredentialStore
{
    public function resolve(array $config): array
    {
        foreach ((array) ($config['encrypted'] ?? []) as $key) {
            if (is_string($key) && is_string($config[$key] ?? null) && LaravelCiphertext::matches($config[$key])) {
                throw UnreadableCredential::ciphertextWithConfigStore($key);
            }
        }

        return $config;
    }
}
