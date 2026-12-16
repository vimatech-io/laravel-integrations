<?php

declare(strict_types=1);

namespace Vimatech\Integrations\Webhooks;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\QueryException;
use Vimatech\Integrations\Contracts\ReleasableEventKeyStore;

/**
 * Database-backed idempotency store. Relies on a unique index on the `key`
 * column: a duplicate insert raises an integrity constraint violation, which
 * means the event has been seen. Any other database failure is re-thrown, so
 * the delivery fails and the provider retries rather than being told the event
 * was already handled.
 */
final class DatabaseEventKeyStore implements ReleasableEventKeyStore
{
    use DetectsConcurrencyErrors;

    public const DEFAULT_TABLE = 'integration_webhook_events';

    private const CLAIM_ATTEMPTS = 3;

    private const PRUNE_CHUNK = 1000;

    public function __construct(
        private readonly ConnectionInterface $connection,
        private readonly string $table,
    ) {}

    public function acquire(string $key, int $ttl): bool
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->claim($key, $ttl);
            } catch (QueryException $e) {
                if ($attempt >= self::CLAIM_ATTEMPTS || ! $this->causedByConcurrencyError($e)) {
                    throw $e;
                }
            }
        }
    }

    private function claim(string $key, int $ttl): bool
    {
        if ($this->insert($key)) {
            return true;
        }

        $expired = $this->connection->table($this->table)
            ->where('key', $key)
            ->where('created_at', '<=', now()->subSeconds($ttl))
            ->delete();

        return $expired > 0 && $this->insert($key);
    }

    public function release(string $key): void
    {
        $this->connection->table($this->table)->where('key', $key)->delete();
    }

    public function prune(int $ttl): int
    {
        $cutoff = now()->subSeconds($ttl);
        $total = 0;

        do {
            $deleted = $this->connection->table($this->table)
                ->where('created_at', '<=', $cutoff)
                ->limit(self::PRUNE_CHUNK)
                ->delete();

            $total += $deleted;
        } while ($deleted === self::PRUNE_CHUNK);

        return $total;
    }

    /**
     * @phpstan-impure
     */
    private function insert(string $key): bool
    {
        $insert = fn () => $this->connection->table($this->table)->insert([
            'key' => $key,
            'created_at' => now(),
        ]);

        try {
            // Inside the caller's transaction, a savepoint: PostgreSQL aborts the
            // whole transaction on a unique violation unless it is rolled back to one.
            $this->connection->transactionLevel() > 0
                ? $this->connection->transaction($insert)
                : $insert();

            return true;
        } catch (QueryException $e) {
            if (! $this->isDuplicate($e)) {
                throw $e;
            }

            return false;
        }
    }

    /**
     * SQLSTATE class 23 is "integrity constraint violation" on MySQL, PostgreSQL
     * and SQLite alike. A missing table, a closed connection or a denied
     * permission carries a different class and is not a duplicate.
     */
    private function isDuplicate(QueryException $e): bool
    {
        return str_starts_with((string) $e->getCode(), '23');
    }
}
