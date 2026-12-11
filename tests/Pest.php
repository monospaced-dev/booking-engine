<?php

use App\Models\ApiKey;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
