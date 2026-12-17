<?php

declare(strict_types=1);

namespace Vimatech\Integrations\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as Config;
use Vimatech\Integrations\Contracts\EventKeyStore;
use Vimatech\Integrations\Webhooks\DatabaseEventKeyStore;
use Vimatech\Integrations\Webhooks\EventTtl;

final class PruneWebhookEventsCommand extends Command
{
    protected $signature = 'integrations:prune-webhook-events';

    protected $description = 'Delete webhook event keys older than integrations.webhooks.event_ttl';

    public function handle(EventKeyStore $store, Config $config): int
    {
        if (! $store instanceof DatabaseEventKeyStore) {
            $this->components->error(
                'integrations.webhooks.event_store is not "database": there is no table to prune.'
            );

            return self::FAILURE;
        }

        $deleted = $store->prune(EventTtl::secondsFrom($config));

        $this->components->info("Pruned {$deleted} webhook event keys.");

        return self::SUCCESS;
    }
}
