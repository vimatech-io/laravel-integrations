<?php

declare(strict_types=1);

namespace Vimatech\Integrations\Tests\Fixtures;

use Illuminate\Contracts\Queue\ShouldQueue;

final class RecordsOriginQueued implements ShouldQueue
{
    /** @var list<array{?string, ?string}> */
    public static array $seen = [];

    public function handle(SerializingPaymentSettled $event): void
    {
        self::$seen[] = [$event->webhookCapability(), $event->webhookDriver()];
    }
}
