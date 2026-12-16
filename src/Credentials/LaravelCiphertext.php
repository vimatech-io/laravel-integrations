<?php

declare(strict_types=1);

namespace Vimatech\Integrations\Credentials;

final class LaravelCiphertext
{
    public static function matches(string $value): bool
    {
        $json = base64_decode($value, true);

        if ($json === false) {
            return false;
        }

        $payload = json_decode($json, true);

        return is_array($payload) && isset($payload['iv'], $payload['value'], $payload['mac']);
    }
}
