<?php

declare(strict_types=1);

namespace Vimatech\Integrations;

use Illuminate\Cache\NullStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use LogicException;
use Vimatech\Integrations\Console\ListIntegrationsCommand;
use Vimatech\Integrations\Console\PruneWebhookEventsCommand;
use Vimatech\Integrations\Contracts\CredentialStore;
use Vimatech\Integrations\Contracts\EventKeyStore;
use Vimatech\Integrations\Credentials\ConfigCredentialStore;
use Vimatech\Integrations\Credentials\EncryptedCredentialStore;
use Vimatech\Integrations\Webhooks\CacheEventKeyStore;
use Vimatech\Integrations\Webhooks\DatabaseEventKeyStore;

/**
 * @phpstan-import-type CapabilityConfig from DriverRegistry
 */
final class IntegrationsServiceProvider extends ServiceProvider
{
    private const CONFIG_PATH = __DIR__.'/../config/integrations.php';

    public function register(): void
    {
        $this->mergeConfigFrom(self::CONFIG_PATH, 'integrations');

        $this->registerRegistry();
        $this->registerCredentialStore();
        $this->registerEventKeyStore();
        $this->registerManager();
    }

    public function boot(): void
    {
        $this->registerRoutes();

        if ($this->app->runningInConsole()) {
            $this->registerPublishing();

            $this->commands([
                ListIntegrationsCommand::class,
                PruneWebhookEventsCommand::class,
            ]);
        }
    }

    private function registerRegistry(): void
    {
        $this->app->singleton(DriverRegistry::class, function (Container $app): DriverRegistry {
            /** @var Config $config */
            $config = $app->make('config');

            /** @var array<string, CapabilityConfig> $capabilities */
            $capabilities = $config->get('integrations.capabilities', []);

            return new DriverRegistry($capabilities);
        });
    }

    private function registerCredentialStore(): void
    {
        $this->app->singleton(CredentialStore::class, function (Container $app): CredentialStore {
            /** @var Config $config */
            $config = $app->make('config');

            $store = $config->get('integrations.credentials.store', 'config');

            return match ($store) {
                'config' => new ConfigCredentialStore,
                'encrypted' => new EncryptedCredentialStore($this->resolve($app, Encrypter::class)),
                default => throw new InvalidArgumentException(sprintf(
                    'Unknown credential store [%s]. Use "config" or "encrypted". '
                    .'Falling back would read your credentials in clear.',
                    is_scalar($store) ? (string) $store : get_debug_type($store),
                )),
            };
        });
    }

    private function registerEventKeyStore(): void
    {
        $this->app->singleton(EventKeyStore::class, function (Container $app): EventKeyStore {
            /** @var Config $config */
            $config = $app->make('config');

            $store = $config->get('integrations.webhooks.event_store', 'cache');

            return match ($store) {
                'database' => new DatabaseEventKeyStore(
                    $app->make(DatabaseManager::class)->connection(),
                    $this->stringConfig($config, 'integrations.webhooks.event_table', DatabaseEventKeyStore::DEFAULT_TABLE),
                ),
                'cache' => new CacheEventKeyStore($this->webhookCache($app, $config)),
                default => throw new InvalidArgumentException(sprintf(
                    'Unknown webhook event store [%s]. Use "cache" or "database". '
                    .'Falling back would downgrade idempotency to the cache store.',
                    is_scalar($store) ? (string) $store : get_debug_type($store),
                )),
            };
        });
    }

    private function registerManager(): void
    {
        $this->app->singleton(IntegrationManager::class, function (Container $app): IntegrationManager {
            return new IntegrationManager(
                $app,
                $this->resolve($app, DriverRegistry::class),
                $this->resolve($app, CredentialStore::class),
            );
        });

        $this->app->alias(IntegrationManager::class, 'integrations');
    }

    private function registerRoutes(): void
    {
        // loadRoutesFrom() already skips loading when routes are cached.
        $this->loadRoutesFrom(__DIR__.'/../routes/webhooks.php');
    }

    private function registerPublishing(): void
    {
        $this->publishes([
            self::CONFIG_PATH => $this->app->configPath('integrations.php'),
        ], 'integrations-config');

        $this->publishesMigrations([
            __DIR__.'/../database/migrations' => $this->app->databasePath('migrations'),
        ], 'integrations-migrations');
    }

    private function webhookCache(Container $app, Config $config): CacheRepository
    {
        $cache = $this->resolve($app, CacheFactory::class)
            ->store($this->nullableStringConfig($config, 'integrations.webhooks.cache_store'));

        if ($cache instanceof Repository && $cache->getStore() instanceof NullStore) {
            throw new InvalidArgumentException(
                'integrations.webhooks.cache_store is a "null" cache store, which keeps nothing: every webhook '
                .'event would be reported as a duplicate and dropped. Use a shared store with an atomic add(), '
                .'or the "database" event store.'
            );
        }

        return $cache;
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $abstract
     * @return T
     */
    private function resolve(Container $app, string $abstract): object
    {
        $instance = $app->make($abstract);

        if (! $instance instanceof $abstract) {
            throw new LogicException(sprintf('[%s] resolved to %s.', $abstract, get_debug_type($instance)));
        }

        return $instance;
    }

    private function stringConfig(Config $config, string $key, string $default): string
    {
        $value = $config->get($key, $default);

        return is_string($value) ? $value : $default;
    }

    private function nullableStringConfig(Config $config, string $key): ?string
    {
        $value = $config->get($key);

        return is_string($value) ? $value : null;
    }
}
