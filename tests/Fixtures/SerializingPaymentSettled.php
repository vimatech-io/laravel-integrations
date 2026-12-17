<?php

declare(strict_types=1);

namespace Vimatech\Integrations\Tests\Fixtures;

use Illuminate\Queue\SerializesModels;
use Vimatech\Integrations\Webhooks\CanonicalEvent;

final class SerializingPaymentSettled extends CanonicalEvent
{
    use SerializesModels;

    public function __construct(public readonly string $reference) {}

    public function idempotencyKey(): string
    {
        return 'serializing-payment-settled:'.$this->reference;
    }
}
