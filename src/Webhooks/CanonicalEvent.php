<?php

declare(strict_types=1);

namespace Vimatech\Integrations\Webhooks;

use LogicException;

/**
 * Base class for normalized, provider-agnostic events produced by a
 * WebhookTranslator and dispatched through Laravel's event system.
 *
 * Consumer packages extend this to define their canonical vocabulary (e.g.
 * InvoiceDelivered, PaymentSettled), each carrying a stable idempotency key.
 */
abstract class CanonicalEvent
{
    // Protected, not private: SerializesModels serializes only the properties
    // reflection lists on the subclass, which omits a parent's private ones.
    protected ?string $webhookCapability = null;

    protected ?string $webhookDriver = null;

    /**
     * A stable, globally-unique key used for webhook idempotency. Repeated
     * deliveries of the same logical event MUST return the same key.
     */
    abstract public function idempotencyKey(): string;

    /**
     * A human-readable event name; defaults to the concrete class name.
     */
    public function name(): string
    {
        return static::class;
    }

    /**
     * @internal called by the webhook pipeline before the event is dispatched
     */
    public function receivedThrough(string $capability, ?string $driver): void
    {
        if ($this->webhookCapability !== null) {
            throw new LogicException('The webhook origin of '.static::class.' is already recorded.');
        }

        $this->webhookCapability = $capability;
        $this->webhookDriver = $driver;
    }

    public function webhookCapability(): ?string
    {
        return $this->webhookCapability;
    }

    /**
     * The driver whose verifier accepted the delivery, or null when a
     * capability-level translator handled it.
     */
    public function webhookDriver(): ?string
    {
        return $this->webhookDriver;
    }
}
