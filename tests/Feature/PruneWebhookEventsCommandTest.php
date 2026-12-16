<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Vimatech\Integrations\Contracts\EventKeyStore;

it('deletes the event keys older than event_ttl', function (): void {
    Schema::create('integration_webhook_events', function (Blueprint $table): void {
        $table->id();
        $table->string('key')->unique();
        $table->timestamp('created_at')->nullable();
    });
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
