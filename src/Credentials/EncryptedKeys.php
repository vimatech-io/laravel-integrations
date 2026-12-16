<?php

declare(strict_types=1);

namespace Vimatech\Integrations\Credentials;

final class EncryptedKeys
{
    /**
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    public static function listedIn(array $config): array
    {
        return array_values(array_filter(
            (array) ($config['encrypted'] ?? []),
            is_string(...),
        ));
    }
}
