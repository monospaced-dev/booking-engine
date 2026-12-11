<?php

use App\Models\ApiKey;
use App\Models\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->a = Tenant::create(['name' => 'salon-a']);
    $this->b = Tenant::create(['name' => 'salon-b']);
});

it('allows the same key name in different tenants but not twice in one', function () {
    $this->artisan('apikey:generate', ['--name' => 'service', '--tenant' => 'salon-a'])->assertSuccessful();
    $this->artisan('apikey:generate', ['--name' => 'service', '--tenant' => 'salon-b'])->assertSuccessful();
    $this->artisan('apikey:generate', ['--name' => 'service', '--tenant' => 'salon-a'])
        ->expectsOutputToContain('already exists for this tenant')->assertFailed();

    expect(ApiKey::where('name', 'service')->pluck('tenant_id')->sort()->values()->all())
        ->toBe([$this->a->id, $this->b->id]);
});

it('enforces per-tenant key names in the database', function () {
    $row = ['tenant_id' => $this->a->id, 'name' => 'service', 'is_active' => true];
    DB::table('api_keys')->insert($row + ['key' => ApiKey::hashKey('one')]);

    expect(fn () => DB::transaction(fn () => DB::table('api_keys')->insert($row + ['key' => ApiKey::hashKey('two')])))
        ->toThrow(fn (QueryException $e) => expect($e->getCode())->toBe('23505'));
});

it('deactivates and reactivates only the key in the named tenant', function (string $command, bool $before, bool $after) {
    $target = ApiKey::create(['tenant_id' => $this->a->id, 'name' => 'service', 'key' => ApiKey::hashKey('a'), 'is_active' => $before]);
    $other = ApiKey::create(['tenant_id' => $this->b->id, 'name' => 'service', 'key' => ApiKey::hashKey('b'), 'is_active' => $before]);

    $this->artisan($command, ['--name' => 'service', '--tenant' => 'salon-a'])->assertSuccessful();

    expect($target->fresh()->is_active)->toBe($after)
        ->and($other->fresh()->is_active)->toBe($before);
})->with([
    ['apikey:deactivate', true, false],
    ['apikey:reactivate', false, true],
]);

it('requires a tenant and an existing key for lifecycle commands', function (string $command, array $options, string $message) {
    $key = ApiKey::create(['tenant_id' => $this->a->id, 'name' => 'service', 'key' => ApiKey::hashKey('a'), 'is_active' => true]);

    $this->artisan($command, $options)->expectsOutputToContain($message)->assertFailed();

    expect($key->fresh()->is_active)->toBeTrue();
})->with([
    'missing tenant' => ['apikey:deactivate', ['--name' => 'service'], 'both --name and --tenant'],
    'missing name' => ['apikey:deactivate', ['--tenant' => 'salon-a'], 'both --name and --tenant'],
    'unknown tenant' => ['apikey:deactivate', ['--name' => 'service', '--tenant' => 'nope'], 'No API key named service'],
    'wrong tenant' => ['apikey:deactivate', ['--name' => 'service', '--tenant' => 'salon-b'], 'No API key named service'],
    'unknown name' => ['apikey:reactivate', ['--name' => 'other', '--tenant' => 'salon-a'], 'No API key named other'],
]);
