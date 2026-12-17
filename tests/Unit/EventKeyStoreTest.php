<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Vimatech\Integrations\Webhooks\CacheEventKeyStore;
use Vimatech\Integrations\Webhooks\DatabaseEventKeyStore;

it('acquires a cache key once', function (): void {
    $store = new CacheEventKeyStore(cache()->store('array'));

    expect($store->acquire('evt-1', 60))->toBeTrue()
        ->and($store->acquire('evt-1', 60))->toBeFalse()
        ->and($store->acquire('evt-2', 60))->toBeTrue();
});

it('acquires a database key once', function (): void {
    createEventsTable();

    $store = new DatabaseEventKeyStore(app('db')->connection(), 'integration_webhook_events');

    expect($store->acquire('evt-1', 60))->toBeTrue()
        ->and($store->acquire('evt-1', 60))->toBeFalse()
        ->and($store->acquire('evt-2', 60))->toBeTrue();
});

it('reports a failed claim instead of calling the event a duplicate', function (): void {
    createEventsTable();
    failQueries('insert', 'HY000');

    $store = new DatabaseEventKeyStore(app('db')->connection(), 'integration_webhook_events');

    expect(fn () => $store->acquire('evt-1', 60))
        ->toThrow(QueryException::class, 'HY000');
});

it('releases a cache key so it can be acquired again', function (): void {
    $store = new CacheEventKeyStore(cache()->store('array'));

    $store->acquire('evt-1', 60);
    $store->release('evt-1');

    expect($store->acquire('evt-1', 60))->toBeTrue();
});

it('releases a database key so it can be acquired again', function (): void {
    createEventsTable();

    $store = new DatabaseEventKeyStore(app('db')->connection(), 'integration_webhook_events');

    $store->acquire('evt-1', 60);
    $store->release('evt-1');

    expect($store->acquire('evt-1', 60))->toBeTrue();
});

it('lets a database key be acquired again once its ttl has passed', function (): void {
    createEventsTable();
    $store = new DatabaseEventKeyStore(app('db')->connection(), 'integration_webhook_events');

    $store->acquire('evt-1', 60);

    $this->travel(59)->seconds();
    expect($store->acquire('evt-1', 60))->toBeFalse();

    $this->travel(2)->seconds();
    expect($store->acquire('evt-1', 60))->toBeTrue()
        ->and($store->acquire('evt-1', 60))->toBeFalse();
});

it('prunes database keys older than the ttl', function (): void {
    createEventsTable();
    $store = new DatabaseEventKeyStore(app('db')->connection(), 'integration_webhook_events');

    $store->acquire('old', 60);
    $this->travel(61)->seconds();
    $store->acquire('recent', 60);

    expect($store->prune(60))->toBe(1)
        ->and(DB::table('integration_webhook_events')->pluck('key')->all())->toBe(['recent']);
});

it('retries a claim that lost a deadlock instead of failing the delivery', function (): void {
    createEventsTable();
    $store = new DatabaseEventKeyStore(app('db')->connection(), 'integration_webhook_events');
    $store->acquire('evt-1', 60);
    $this->travel(61)->seconds();

    failQueries('delete', '40001', times: 1);

    expect($store->acquire('evt-1', 60))->toBeTrue()
        ->and($store->acquire('evt-1', 60))->toBeFalse();
});

it('gives up on a claim that keeps deadlocking with the database error, never a duplicate', function (): void {
    createEventsTable();
    $store = new DatabaseEventKeyStore(app('db')->connection(), 'integration_webhook_events');

    failQueries('insert', '40001');

    expect(fn () => $store->acquire('evt-1', 60))->toThrow(QueryException::class, '40001');
});

it('prunes in bounded chunks so a large backlog does not hold one long delete', function (): void {
    createEventsTable();
    DB::table('integration_webhook_events')->insert(array_map(
        fn (int $i): array => ['key' => "evt-{$i}", 'created_at' => now()->subDay()],
        range(1, 2500),
    ));
    $store = new DatabaseEventKeyStore(app('db')->connection(), 'integration_webhook_events');

    $deletes = [];
    DB::listen(function ($query) use (&$deletes): void {
        if (str_starts_with(strtolower($query->sql), 'delete')) {
            $deletes[] = $query->sql;
        }
    });

    expect($store->prune(60))->toBe(2500)
        ->and(DB::table('integration_webhook_events')->count())->toBe(0)
        ->and(count($deletes))->toBeGreaterThan(2);
});

it('claims inside a savepoint when the caller holds a transaction, so a duplicate leaves it usable', function (): void {
    createEventsTable();
    $connection = app('db')->connection();
    $store = new DatabaseEventKeyStore($connection, 'integration_webhook_events');

    $insertLevels = [];
    $connection->beforeExecuting(function (string $query) use ($connection, &$insertLevels): void {
        if (str_starts_with(strtolower($query), 'insert')) {
            $insertLevels[] = $connection->transactionLevel();
        }
    });

    $connection->transaction(function () use ($store): void {
        expect($store->acquire('evt-1', 60))->toBeTrue()
            ->and($store->acquire('evt-1', 60))->toBeFalse()
            ->and($store->acquire('evt-2', 60))->toBeTrue();
    });

    expect($insertLevels)->toBe([2, 2, 2]);
});
