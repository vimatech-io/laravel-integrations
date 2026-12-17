<?php

declare(strict_types=1);

namespace Vimatech\Integrations\Contracts;

/**
 * An event key store that can give a claimed key back, so that a delivery
 * whose listeners failed is processed again when the provider retries it.
 */
interface ReleasableEventKeyStore extends EventKeyStore
{
    public function release(string $key): void;
}
