<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Vimatech\Integrations\Webhooks\CacheEventKeyStore;
use Vimatech\Integrations\Webhooks\DatabaseEventKeyStore;

it('acquires a cache key once', function (): void {
    $store = new CacheEventKeyStore(cache()->store('array'));

    expect($store->acquire('evt-1', 60))->toBeTrue()
        ->and($store->acquire('evt-1', 60))->toBeFalse()
        ->and($store->acquire('evt-2', 60))->toBeTrue();
});

function createEventsTable(): void
{
    Schema::create('integration_webhook_events', function (Blueprint $table): void {
        $table->id();
        $table->string('key')->unique();
        $table->timestamp('created_at')->nullable();
    });
}

it('acquires a database key once', function (): void {
    createEventsTable();

    $store = new DatabaseEventKeyStore(app('db')->connection(), 'integration_webhook_events');

    expect($store->acquire('evt-1', 60))->toBeTrue()
        ->and($store->acquire('evt-1', 60))->toBeFalse()
        ->and($store->acquire('evt-2', 60))->toBeTrue();
});

it('reports a database failure instead of calling the event a duplicate', function (): void {
    // no table created: the insert fails for a reason that is not a duplicate key
    $store = new DatabaseEventKeyStore(app('db')->connection(), 'integration_webhook_events');

    expect(fn () => $store->acquire('evt-1', 60))
        ->toThrow(QueryException::class);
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
