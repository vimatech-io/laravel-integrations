<?php

declare(strict_types=1);

namespace Vimatech\Integrations\Credentials;

use Vimatech\Integrations\Exceptions\DriverNotConfigured;

final class EncryptedKeys
{
    /**
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    public static function listedIn(array $config): array
    {
        $entry = $config['encrypted'] ?? [];

        if (is_string($entry)) {
            return [$entry];
        }

        if (! is_array($entry) || ! array_is_list($entry) || array_filter($entry, is_string(...)) !== $entry) {
            throw DriverNotConfigured::encryptedKeys(get_debug_type($entry));
        }

        return $entry;
    }
}
