<?php

declare(strict_types=1);

namespace Vimatech\Integrations\Webhooks;

use Illuminate\Contracts\Config\Repository as Config;
use InvalidArgumentException;

final class EventTtl
{
    private const DEFAULT = 86400;

    public static function secondsFrom(Config $config): int
    {
        $ttl = $config->get('integrations.webhooks.event_ttl') ?? self::DEFAULT;

        if (is_string($ttl) && ctype_digit($ttl)) {
            $ttl = (int) $ttl;
        }

        if (! is_int($ttl) || $ttl <= 0) {
            throw new InvalidArgumentException(sprintf(
                'integrations.webhooks.event_ttl must be a positive number of seconds, [%s] given. '
                .'The cache store refuses a key with no lifetime, which would treat every event as a duplicate.',
                is_scalar($ttl) ? (string) $ttl : get_debug_type($ttl),
            ));
        }

        return $ttl;
    }
}
