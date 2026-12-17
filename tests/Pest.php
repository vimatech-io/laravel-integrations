<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Vimatech\Integrations\DriverRegistry;
use Vimatech\Integrations\IntegrationManager;
use Vimatech\Integrations\Tests\Fixtures\StandaloneTranslator;
use Vimatech\Integrations\Tests\Fixtures\StripeGateway;
use Vimatech\Integrations\Tests\Fixtures\StripeWebhookGateway;
use Vimatech\Integrations\Tests\TestCase;

uses(TestCase::class)->in(__DIR__);

function postWebhook(array $events, string $signature = 'whsec_test'): TestResponse
{
    return test()->postJson(
        'integrations/webhooks/einvoice',
        ['events' => $events],
        ['X-Signature' => $signature],
    );
}

function postSigned(string $uri, string $signature, string $reference = 'inv-1'): TestResponse
{
    return test()->postJson($uri, ['events' => [['reference' => $reference, 'amount' => 1000]]], ['X-Signature' => $signature]);
}

function configureLiveAndSandbox(?array $webhookDrivers): void
{
    config()->set('integrations.capabilities.einvoice', [
        'default' => 'live',
        'drivers' => [
            'live' => ['class' => StripeWebhookGateway::class, 'secret' => 'whsec_live'],
            'sandbox' => ['class' => StripeWebhookGateway::class, 'secret' => 'whsec_sandbox'],
        ],
        'webhooks' => array_filter(['enabled' => true, 'drivers' => $webhookDrivers], fn ($v) => $v !== null),
    ]);

    app()->forgetInstance(DriverRegistry::class);
    app()->forgetInstance(IntegrationManager::class);
}

function createEventsTable(): void
{
    Schema::create('integration_webhook_events', function (Blueprint $table): void {
        $table->id();
        $table->string('key')->unique();
        $table->timestamp('created_at')->nullable()->index();
    });
}

function configureTranslatorWithDrivers(array $webhooks = []): void
{
    config()->set('integrations.capabilities.mixed', [
        'default' => 'live',
        'drivers' => [
            'live' => ['class' => StripeGateway::class],
            'sandbox' => ['class' => StripeGateway::class],
        ],
        'webhooks' => ['enabled' => true, 'translator' => StandaloneTranslator::class] + $webhooks,
    ]);

    app()->forgetInstance(DriverRegistry::class);
    app()->forgetInstance(IntegrationManager::class);
}

function failQueries(string $statement, string $sqlstate, int $times = PHP_INT_MAX): void
{
    $connection = app('db')->connection();

    $connection->beforeExecuting(function (string $query) use ($connection, $statement, $sqlstate, &$times): void {
        if (! str_starts_with(strtolower($query), $statement) || $times-- <= 0) {
            return;
        }

        $cause = new class($sqlstate) extends PDOException
        {
            public function __construct(string $sqlstate)
            {
                parent::__construct("SQLSTATE[{$sqlstate}]: simulated failure");
                $this->code = $sqlstate;
                $this->errorInfo = [$sqlstate, 0, 'simulated failure'];
            }
        };

        throw new QueryException($connection->getName(), $query, [], $cause);
    });
}
