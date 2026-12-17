<?php

declare(strict_types=1);

namespace Vimatech\Integrations\Tests\Fixtures;

use Illuminate\Http\Request;
use Vimatech\Integrations\Contracts\WebhookTranslator;
use Vimatech\Integrations\Webhooks\CanonicalEvent;

final class ContainerEventTranslator implements WebhookTranslator
{
    public function verify(Request $request): bool
    {
        return true;
    }

    public function translate(Request $request): iterable
    {
        /** @var CanonicalEvent $event */
        $event = app('integrations.test.event');

        yield $event;
    }
}
