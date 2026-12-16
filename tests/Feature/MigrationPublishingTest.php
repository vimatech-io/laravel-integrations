<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

it('lets the published migration be dated when the consumer publishes it', function () {
    $packageMigrations = realpath(__DIR__.'/../../database/migrations');

    $registered = array_map(
        fn (string $path): string => (string) realpath($path),
        ServiceProvider::publishableMigrationPaths()
    );

    expect($registered)->toContain($packageMigrations);
});

it('creates and drops the table named by webhooks.event_table', function () {
    config()->set('integrations.webhooks.event_table', 'custom_webhook_events');

    $migration = require __DIR__.'/../../database/migrations/0001_01_01_000000_create_integration_webhook_events_table.php';

    $migration->up();
    expect(Schema::hasTable('custom_webhook_events'))->toBeTrue();

    $migration->down();
    expect(Schema::hasTable('custom_webhook_events'))->toBeFalse();
});

it('publishes a migration that does not depend on package classes', function () {
    $source = file_get_contents(__DIR__.'/../../database/migrations/0001_01_01_000000_create_integration_webhook_events_table.php');

    expect($source)->not->toContain('Vimatech\\');
});

it('indexes created_at so pruning does not scan the whole table', function () {
    $migration = require __DIR__.'/../../database/migrations/0001_01_01_000000_create_integration_webhook_events_table.php';
    $migration->up();

    expect(Schema::hasIndex('integration_webhook_events', ['created_at']))->toBeTrue();
});
