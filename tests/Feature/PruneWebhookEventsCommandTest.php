<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Vimatech\Integrations\Contracts\EventKeyStore;

it('deletes the event keys older than event_ttl', function (): void {
    createEventsTable();
    config()->set('integrations.webhooks.event_store', 'database');
    config()->set('integrations.webhooks.event_ttl', 3600);
    app()->forgetInstance(EventKeyStore::class);

    app(EventKeyStore::class)->acquire('old', 3600);
    $this->travel(2)->hours();
    app(EventKeyStore::class)->acquire('recent', 3600);

    $this->artisan('integrations:prune-webhook-events')
        ->expectsOutputToContain('Pruned 1')
        ->assertSuccessful();

    expect(DB::table('integration_webhook_events')->pluck('key')->all())->toBe(['recent']);
});

it('fails when the event store is not the database', function (): void {
    $this->artisan('integrations:prune-webhook-events')
        ->expectsOutputToContain('database')
        ->assertFailed();
});
