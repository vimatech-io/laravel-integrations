<?php

declare(strict_types=1);

namespace Vimatech\Integrations\Webhooks;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;
use Vimatech\Integrations\Contracts\EventKeyStore;
use Vimatech\Integrations\Contracts\ReleasableEventKeyStore;
use Vimatech\Integrations\Contracts\WebhookTranslator;
use Vimatech\Integrations\DriverRegistry;
use Vimatech\Integrations\Events\WebhookReceived;
use Vimatech\Integrations\Events\WebhookRejected;
use Vimatech\Integrations\Exceptions\IntegrationException;
use Vimatech\Integrations\IntegrationManager;

/**
 * Generic inbound webhook endpoint:
 *
 *     POST {prefix}/{capability}/{driver?}
 *
 * Verifies the request, translates it to canonical events, enforces
 * idempotency and dispatches each event.
 */
final class WebhookController
{
    public function __construct(
        private readonly IntegrationManager $manager,
        private readonly DriverRegistry $registry,
        private readonly EventKeyStore $store,
        private readonly Dispatcher $events,
        private readonly Container $container,
        private readonly Config $config,
        private readonly ExceptionHandler $exceptions,
    ) {}

    public function __invoke(Request $request, string $capability, ?string $driver = null): JsonResponse
    {
        if (! $this->registry->webhooksEnabled($capability)) {
            throw new NotFoundHttpException("Webhooks are not enabled for capability [{$capability}].");
        }

        $segment = $driver;
        $driver = $this->webhookDriver($capability, $segment);
        $translator = $this->resolveTranslator($capability, $driver, $segment);

        if (! $translator->verify($request)) {
            WebhookRejected::dispatch($capability, $driver, 'signature');

            throw new HttpException(403, 'Invalid webhook signature.');
        }

        // Fires on every accepted delivery (including redeliveries); only the
        // translated canonical events below are de-duplicated.
        WebhookReceived::dispatch($capability, $driver, $request->all());

        $ttl = EventTtl::secondsFrom($this->config);
        $processed = 0;

        foreach ($translator->translate($request) as $event) {
            $key = $event->idempotencyKey();

            if (! $this->store->acquire($key, $ttl)) {
                continue; // Duplicate delivery, already handled.
            }

            $event->receivedThrough($capability, $driver);

            try {
                $this->events->dispatch($event);
            } catch (Throwable $e) {
                $this->release($key);

                throw $e;
            }

            $processed++;
        }

        return new JsonResponse(['ok' => true, 'processed' => $processed]);
    }

    private function release(string $key): void
    {
        if (! $this->store instanceof ReleasableEventKeyStore) {
            return;
        }

        try {
            $this->store->release($key);
        } catch (Throwable $releaseFailure) {
            $this->exceptions->report($releaseFailure);
        }
    }

    private function resolveTranslator(string $capability, ?string $driver, ?string $segment): WebhookTranslator
    {
        $translatorClass = $this->registry->webhookTranslator($capability);

        if ($translatorClass !== null) {
            /** @var object $translator */
            $translator = $this->container->make($translatorClass);

            if (! $translator instanceof WebhookTranslator) {
                throw new IntegrationException(
                    "Configured webhook translator [{$translatorClass}] for [{$capability}] must implement "
                    .WebhookTranslator::class.'.'
                );
            }

            return $translator;
        }

        $resolved = $this->manager->driver($capability, $driver);

        if (! $resolved instanceof WebhookTranslator && $segment !== null) {
            throw new NotFoundHttpException("Driver [{$segment}] does not translate webhooks for capability [{$capability}].");
        }

        if (! $resolved instanceof WebhookTranslator) {
            throw new IntegrationException(
                "Driver for capability [{$capability}] does not implement ".WebhookTranslator::class
                .' and no translator is configured.'
            );
        }

        return $resolved;
    }

    /**
     * The URL segment picks the verifier, so it is only honoured for a configured
     * driver that the capability exposes for webhooks. A capability-level
     * translator verifies every delivery itself: the segment then names nothing.
     */
    private function webhookDriver(string $capability, ?string $segment): ?string
    {
        $exposed = $this->registry->webhookDrivers($capability);

        if ($this->registry->webhookTranslator($capability) !== null) {
            return null;
        }

        if ($segment !== null && ! array_key_exists($segment, $this->registry->drivers($capability))) {
            throw new NotFoundHttpException("Driver [{$segment}] is not configured for capability [{$capability}].");
        }

        $driver = $segment ?? $this->registry->defaultKey($capability);

        if ($driver !== null && $exposed !== null && ! in_array($driver, $exposed, true)) {
            throw new NotFoundHttpException("Driver [{$driver}] does not receive webhooks for capability [{$capability}].");
        }

        return $driver;
    }
}
