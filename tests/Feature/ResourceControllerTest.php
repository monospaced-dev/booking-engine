<?php

use App\Models\Resource;
use Illuminate\Support\Facades\Schema;

it('creates a resource by identity alone with 201 and finds it with 200', function () {
    $this->withHeaders(apiKeyHeader());
    $payload = ['external_type' => 'inspector', 'external_id' => 123];
    $created = $this->postJson('/api/resources', $payload)->assertCreated()->assertJsonPath('created', true);
    $found = $this->postJson('/api/resources', $payload)->assertOk()->assertJsonPath('created', false);
    expect($created->json('id'))->toBe($found->json('id'));
    expect(array_keys($created->json()))->toEqualCanonicalizing(['id', 'external_type', 'external_id', 'active', 'deactivated_at', 'created']);
    $created->assertJsonPath('active', true)->assertJsonPath('deactivated_at', null);
    $this->assertDatabaseCount('resources', 1);
});

it('validates resource creation fields', function (array $payload, string $field) {
    $this->withHeaders(apiKeyHeader())->postJson('/api/resources', $payload)->assertUnprocessable()
        ->assertJsonValidationErrors($field)->assertJsonPath('code', 'validation_failed');
    $this->assertDatabaseCount('resources', 0);
})->with([
    [[], 'external_type'],
    [['external_type' => 'inspector'], 'external_id'],
    [['external_type' => 'inspector', 'external_id' => 'has space'], 'external_id'],
    [['external_type' => 'inspector', 'external_id' => 'slash/id'], 'external_id'],
    [['external_type' => 'inspector', 'external_id' => str_repeat('a', 256)], 'external_id'],
    [['external_type' => 'inspector', 'external_id' => 1.5], 'external_id'],
    [['external_type' => 'inspector', 'external_id' => true], 'external_id'],
    [['external_type' => 'inspector', 'external_id' => ['1']], 'external_id'],
    [['external_type' => 7, 'external_id' => 1], 'external_type'],
    [['external_type' => str_repeat('t', 256), 'external_id' => 1], 'external_type'],
]);

it('accepts string identifiers and returns every external_id as a string', function (int|string $externalId, string $stored) {
    $this->withHeaders(apiKeyHeader())->postJson('/api/resources', ['external_type' => 'stylist', 'external_id' => $externalId])
        ->assertCreated()->assertJsonPath('external_id', $stored)
        ->assertOpenApi('/resources', 'post');
    expect(Resource::sole()->getRawOriginal('external_id'))->toBe($stored);
})->with([
    'integer' => [123, '123'],
    'uuid' => ['3f2a9c1e-8b7d-4e6f-a5c4-1d2e3f4a5b6c', '3f2a9c1e-8b7d-4e6f-a5c4-1d2e3f4a5b6c'],
    'ulid' => ['01JF3Q8Z5X2M7K9V4T6B1N0C8D', '01JF3Q8Z5X2M7K9V4T6B1N0C8D'],
    'prefixed' => ['stylist:12', 'stylist:12'],
    'max length' => [str_repeat('a', 255), str_repeat('a', 255)],
]);

it('treats the integer and string forms of an id as one identity', function () {
    $this->withHeaders(apiKeyHeader());
    $created = $this->postJson('/api/resources', ['external_type' => 'stylist', 'external_id' => 42])->assertCreated();
    $found = $this->postJson('/api/resources', ['external_type' => 'stylist', 'external_id' => '42'])
        ->assertOk()->assertJsonPath('created', false);
    expect($found->json('id'))->toBe($created->json('id'));
    $this->assertDatabaseCount('resources', 1);
});

it('copies a string external_id onto bookings', function () {
    $this->withHeaders(apiKeyHeader());
    $id = $this->postJson('/api/resources', ['external_type' => 'stylist', 'external_id' => 'stylist:ab12'])->json('id');
    $this->postJson("/api/resources/{$id}/bookings", ['starts_at' => '2026-12-01T09:00:00-06:00', 'ends_at' => '2026-12-01T10:00:00-06:00'])
        ->assertCreated()->assertJsonPath('external_id', 'stylist:ab12')
        ->assertOpenApi('/resources/{resource}/bookings', 'post');
    $this->getJson("/api/resources/{$id}/bookings".listWindow())->assertOk()->assertJsonPath('0.external_id', 'stylist:ab12');
});

it('stores external_id as varchar on resources and bookings', function () {
    foreach (['resources', 'bookings'] as $table) {
        expect(Schema::getColumnType($table, 'external_id'))->toBe('varchar');
    }
});

it('ignores obsolete timezone input when finding a resource', function () {
    $resource = Resource::factory()->create();
    $before = $resource->fresh()->getAttributes();
    $this->withHeaders(apiKeyHeader())->postJson('/api/resources', [
        'external_type' => $resource->external_type, 'external_id' => $resource->external_id, 'timezone' => 'not/a/zone',
    ])->assertOk()->assertJsonMissingPath('timezone')->assertJsonPath('created', false);
    expect($resource->fresh()->getAttributes())->toEqual($before);
});

it('removes resource timezone storage and the PUT endpoint', function () {
    $resource = Resource::factory()->create();
    $this->withHeaders(apiKeyHeader())->putJson("/api/resources/{$resource->id}", ['timezone' => 'UTC'])
        ->assertStatus(405)->assertJsonPath('code', 'method_not_allowed');
    expect(Schema::hasColumn('resources', 'timezone'))->toBeFalse();
});
