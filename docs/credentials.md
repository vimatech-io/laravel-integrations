# Credentials and secure storage

How driver credentials are read, encrypted and replaced with another backend.

By default, credentials are read straight from config (`store => 'config'`). Set `store => 'encrypted'` to decrypt the keys listed in a driver's `encrypted` array with Laravel's encrypter:

```php
'drivers' => [
    'chorus_pro' => [
        'class'     => ChorusProAdapter::class,
        'api_key'   => env('CHORUS_PRO_KEY'),   // ciphertext at rest
        'encrypted' => ['api_key'],
    ],
],
```

Make the ciphertext with your application's encrypter, on a machine that has the production `APP_KEY`. Put the output in the environment variable:

```bash
php artisan tinker --execute="echo Crypt::encryptString('sk_live_...');"
```

Credentials are strings. Both `Crypt::encryptString()` and `encrypt()` of a string work. `encrypt()` of anything else (an integer, a boolean, an array) throws `UnreadableCredential`.

## When two forms look alike

The package cannot always tell `encryptString()` and `encrypt()` apart. It guesses from the clear text:

- If an `encryptString()` value looks like a serialized string, such as `s:4:"abcd";`, it is read as `abcd`.
- If it looks like a serialized non-string, such as `N;`, `b:1;` or `i:5;`, it is refused.

You will only meet this if a real secret has that exact shape.

## Rotating the key

The ciphertext is bound to `APP_KEY`. When you rotate the key, keep the old one in `APP_PREVIOUS_KEYS` until every credential is re-encrypted.

## What is refused

- A listed value that is Laravel ciphertext but cannot be decrypted (another `APP_KEY`, or an altered value) throws `UnreadableCredential` when the driver is resolved. It never reaches the adapter.
- A listed value that is not ciphertext is still used as it is. It raises an `E_USER_DEPRECATED` notice, logged through Laravel's `deprecations` channel when one is configured. Version 2.0 will refuse it.
- With `store => 'config'`, a listed value that is Laravel ciphertext throws `DriverNotConfigured` instead of reaching the adapter. Switch the store to `encrypted`.
- Plaintext values are untouched, so the same driver config works with `config` locally and `encrypted` in production.
- Both stores read `encrypted` as a list of keys or a single key name, and refuse anything else.

## Using another backend

To keep credentials in [`vimatech/laravel-secure-fields`](https://github.com/vimatech-io/laravel-secure-fields) or any other backend, bind your own `CredentialStore`. The package assumes no vendor:

```php
use Vimatech\Integrations\Contracts\CredentialStore;

$this->app->singleton(CredentialStore::class, SecureFieldsCredentialStore::class);
```
