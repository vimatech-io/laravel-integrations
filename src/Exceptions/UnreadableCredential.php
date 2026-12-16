<?php

declare(strict_types=1);

namespace Vimatech\Integrations\Exceptions;

use Throwable;

final class UnreadableCredential extends IntegrationException
{
    public static function undecryptable(string $key, ?Throwable $previous = null): self
    {
        return new self(
            "Credential [{$key}] is Laravel ciphertext that the application key cannot decrypt: it was "
            .'encrypted with another APP_KEY or has been altered. Add the old key to APP_PREVIOUS_KEYS or '
            .'re-encrypt the value with the current one.',
            previous: $previous,
        );
    }

    public static function notAString(string $key): self
    {
        return new self(
            "Credential [{$key}] decrypts to a serialized value that is not a string. Encrypt the credential "
            .'as a string, with Crypt::encryptString() or encrypt() of a string.'
        );
    }
}
