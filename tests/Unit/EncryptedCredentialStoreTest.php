<?php

declare(strict_types=1);

use Illuminate\Contracts\Encryption\Encrypter as EncrypterContract;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use Vimatech\Integrations\Credentials\ConfigCredentialStore;
use Vimatech\Integrations\Credentials\EncryptedCredentialStore;
use Vimatech\Integrations\DriverRegistry;
use Vimatech\Integrations\Exceptions\DriverNotConfigured;
use Vimatech\Integrations\Exceptions\UnreadableCredential;
use Vimatech\Integrations\IntegrationManager;
use Vimatech\Integrations\Tests\Fixtures\StripeGateway;

it('decrypts only the listed credential keys', function (): void {
    $encrypter = app('encrypter');
    $store = new EncryptedCredentialStore($encrypter);

    $resolved = $store->resolve([
        'class' => 'Foo',
        'api_key' => $encrypter->encrypt('secret-value'),
        'public' => 'plain',
        'encrypted' => ['api_key'],
    ]);

    expect($resolved['api_key'])->toBe('secret-value')
        ->and($resolved['public'])->toBe('plain')
        ->and($resolved)->not->toHaveKey('encrypted');
});

it('decrypts a value produced by encryptString()', function (): void {
    $store = new EncryptedCredentialStore(app('encrypter'));

    $resolved = $store->resolve([
        'api_key' => Crypt::encryptString('secret-value'),
        'encrypted' => ['api_key'],
    ]);

    expect($resolved['api_key'])->toBe('secret-value');
});

it('refuses ciphertext it cannot decrypt instead of handing it to the adapter', function (): void {
    $foreign = (new Encrypter(random_bytes(32), 'aes-256-cbc'))->encryptString('sk_live_real');
    $store = new EncryptedCredentialStore(app('encrypter'));

    expect(fn () => $store->resolve(['api_key' => $foreign, 'encrypted' => ['api_key']]))
        ->toThrow(UnreadableCredential::class, 'Credential [api_key]');
});

it('keeps passing a plaintext value through, with a deprecation notice', function (): void {
    $notices = [];
    set_error_handler(function (int $level, string $message) use (&$notices): bool {
        $notices[] = [$level, $message];

        return true;
    });

    try {
        $resolved = (new EncryptedCredentialStore(app('encrypter')))->resolve([
            'api_key' => 'not-encrypted',
            'encrypted' => ['api_key'],
        ]);
    } finally {
        restore_error_handler();
    }

    expect($resolved['api_key'])->toBe('not-encrypted')
        ->and($notices)->toHaveCount(1)
        ->and($notices[0][0])->toBe(E_USER_DEPRECATED)
        ->and($notices[0][1])->toContain('[api_key]')->not->toContain('not-encrypted');
});

it('decrypts credentials through the manager before building the driver', function (): void {
    $encrypter = app('encrypter');

    $registry = new DriverRegistry([
        'payments' => [
            'default' => 'stripe',
            'drivers' => [
                'stripe' => [
                    'class' => StripeGateway::class,
                    'api_key' => $encrypter->encrypt('top-secret'),
                    'encrypted' => ['api_key'],
                ],
            ],
        ],
    ]);

    $manager = new IntegrationManager(app(), $registry, new EncryptedCredentialStore($encrypter));

    /** @var StripeGateway $driver */
    $driver = $manager->driver('payments', 'stripe');

    expect($driver->config()['api_key'])->toBe('top-secret')
        ->and($driver->config())->not->toHaveKey('encrypted');
});

it('refuses ciphertext listed as encrypted when the store is config', function (): void {
    expect(fn () => (new ConfigCredentialStore)->resolve([
        'api_key' => Crypt::encryptString('sk_live'),
        'encrypted' => ['api_key'],
    ]))->toThrow(DriverNotConfigured::class, 'credentials.store');
});

it('leaves plaintext listed as encrypted alone when the store is config', function (): void {
    $resolved = (new ConfigCredentialStore)->resolve([
        'api_key' => 'sk_test_local',
        'encrypted' => ['api_key'],
    ]);

    expect($resolved['api_key'])->toBe('sk_test_local');
});

it('still accepts a config store driver whose encrypted entry is a single key', function (): void {
    $resolved = (new ConfigCredentialStore)->resolve(['api_key' => 'sk_test_local', 'encrypted' => 'api_key']);

    expect($resolved['api_key'])->toBe('sk_test_local');
});

it('refuses a value encrypt() made from something other than a string', function (mixed $value): void {
    $store = new EncryptedCredentialStore(app('encrypter'));

    expect(fn () => $store->resolve(['api_key' => encrypt($value), 'encrypted' => ['api_key']]))
        ->toThrow(UnreadableCredential::class, 'Credential [api_key]');
})->with([12345, true, 1.5, null, [['user' => 'u']]]);

it('reads an encrypted entry given as a single key, like the config store', function (): void {
    $resolved = (new EncryptedCredentialStore(app('encrypter')))->resolve([
        'api_key' => Crypt::encryptString('secret-value'),
        'encrypted' => 'api_key',
    ]);

    expect($resolved['api_key'])->toBe('secret-value');
});

it('refuses an encrypted entry that is neither a key name nor a list of key names', function (string $store, mixed $entry): void {
    $resolver = $store === 'config' ? new ConfigCredentialStore : new EncryptedCredentialStore(app('encrypter'));

    expect(fn () => $resolver->resolve(['api_key' => Crypt::encryptString('sk_x'), 'encrypted' => $entry]))
        ->toThrow(DriverNotConfigured::class, "'encrypted'");
})->with(['config', 'encrypted'])->with([
    'true' => [true],
    'int' => [1],
    'assoc' => [['api_key' => true]],
    'nested' => [[['api_key']]],
]);

it('refuses a custom encrypter that decrypts to something other than a string', function (): void {
    $encrypter = Mockery::mock(EncrypterContract::class);
    $encrypter->shouldReceive('decrypt')->andReturn(['not', 'a', 'string']);

    expect(fn () => (new EncryptedCredentialStore($encrypter))->resolve([
        'api_key' => Crypt::encryptString('sk_x'),
        'encrypted' => ['api_key'],
    ]))->toThrow(UnreadableCredential::class, 'Credential [api_key] decrypts to a value that is not a string');
});
