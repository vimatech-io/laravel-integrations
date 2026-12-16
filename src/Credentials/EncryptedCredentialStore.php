<?php

declare(strict_types=1);

namespace Vimatech\Integrations\Credentials;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use Vimatech\Integrations\Contracts\CredentialStore;
use Vimatech\Integrations\Exceptions\UnreadableCredential;

/**
 * Decrypts the credential keys listed in a driver's `encrypted` array using
 * Laravel's Encrypter. Accepts the output of both encryptString() and
 * encrypt() of a string. Ciphertext that cannot be decrypted is refused.
 *
 * For credentials stored with a dedicated package such as
 * vimatech/laravel-secure-fields, bind your own CredentialStore.
 */
final class EncryptedCredentialStore implements CredentialStore
{
    private const SERIALIZED_NON_STRING = '/\A(?:N;|b:[01];|i:-?\d+;|d:[^;]+;|a:\d+:\{.*\}|[OCE]:\d+:".*)\z/s';

    public function __construct(private readonly Encrypter $encrypter) {}

    public function resolve(array $config): array
    {
        foreach (EncryptedKeys::listedIn($config) as $key) {
            if (! isset($config[$key]) || ! is_string($config[$key])) {
                continue;
            }

            $config[$key] = $this->decrypt($key, $config[$key]);
        }

        unset($config['encrypted']);

        return $config;
    }

    private function decrypt(string $key, string $value): string
    {
        if (! LaravelCiphertext::matches($value)) {
            trigger_error(
                "Credential [{$key}] is listed under 'encrypted' but is not Laravel ciphertext, so it was "
                .'used in clear. vimatech/laravel-integrations 2.0 will refuse it.',
                E_USER_DEPRECATED,
            );

            return $value;
        }

        try {
            $plain = $this->encrypter->decrypt($value, false);
        } catch (DecryptException $e) {
            throw UnreadableCredential::undecryptable($key, $e);
        }

        if (! is_string($plain)) {
            throw UnreadableCredential::undecryptable($key);
        }

        if (preg_match(self::SERIALIZED_NON_STRING, $plain) === 1) {
            throw UnreadableCredential::notAString($key);
        }

        return $this->unwrapSerializedString($plain);
    }

    /**
     * encrypt() serializes before encrypting, encryptString() does not.
     * Ambiguous by nature: encryptString('s:4:"abcd";') is read as 'abcd'.
     */
    private function unwrapSerializedString(string $plain): string
    {
        if (preg_match('/\As:(\d+):"(.*)";\z/s', $plain, $matches) === 1 && strlen($matches[2]) === (int) $matches[1]) {
            return $matches[2];
        }

        return $plain;
    }
}
