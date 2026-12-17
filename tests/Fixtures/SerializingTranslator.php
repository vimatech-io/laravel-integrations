<?php

declare(strict_types=1);

namespace Vimatech\Integrations\Tests\Fixtures;

use Illuminate\Http\Request;
use Vimatech\Integrations\Contracts\Driver;
use Vimatech\Integrations\Contracts\WebhookTranslator;

final class SerializingTranslator implements Driver, WebhookTranslator
{
    public function verify(Request $request): bool
    {
        return true;
    }

    public function translate(Request $request): iterable
    {
        yield new SerializingPaymentSettled((string) $request->input('reference'));
    }
}
