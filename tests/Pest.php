<?php

use App\Models\ApiKey;
use App\Models\Tenant;
use App\Webhooks\HostResolver;
use App\Webhooks\WebhookOutbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\OpenApi;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

function apiKeyHeader(?int $tenantId = null): array
{
    $plainKey = 'test-plain-key-'.uniqid();

    ApiKey::create([
        'tenant_id' => $tenantId ?? Tenant::where('name', 'default')->value('id'),
        'name' => 'test-key-'.uniqid(),
        'key' => ApiKey::hashKey($plainKey),
        'is_active' => true,
    ]);

    return ['X-API-Key' => $plainKey];
}

/** Query string for the required list window; covers every 2026 fixture (365 days). */
function listWindow(string $from = '2026-01-01T00:00:00Z', string $to = '2027-01-01T00:00:00Z'): string
{
    return '?'.http_build_query(['from' => $from, 'to' => $to]);
}

TestResponse::macro('assertOpenApi', function (string $path, string $method) {
    OpenApi::assertResponse($this, $path, $method);

    return $this;
});

pest()->extend(TestCase::class)->in('Integration');

/**
 * Answer DNS lookups from a fixed table, so webhook URL checks never touch the
 * network. Unlisted names don't resolve.
 *
 * @param  array<string, list<string>>  $hosts
 */
function fakeDns(array $hosts = ['hooks.example.com' => ['93.184.216.34']]): void
{
    app()->instance(HostResolver::class, new class($hosts) extends HostResolver
    {
        public function __construct(private array $hosts) {}

        public function resolve(string $host): array
        {
            return $this->hosts[$host] ?? [];
        }
    });
}

/** Register a webhook for the current headers' tenant; returns the create response body (with the secret). */
function registerWebhook(array $events = WebhookOutbox::EVENTS, string $url = 'https://hooks.example.com/booking-engine', array $headers = []): array
{
    return test()->postJson('/api/webhooks', ['url' => $url, 'events' => $events], $headers)->assertCreated()->json();
}

/** Recorded webhook events, oldest first, as [type, data]. */
function webhookEvents(): array
{
    return DB::table('webhook_events')->orderBy('id')->get()
        ->map(fn ($e) => ['type' => $e->type, 'data' => json_decode($e->payload, true)])->all();
}
