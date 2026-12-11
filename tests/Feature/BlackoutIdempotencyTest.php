<?php

use App\Models\Resource;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->resource = Resource::factory()->create();
    $this->withHeaders(apiKeyHeader());
    $this->path = "/api/resources/{$this->resource->id}/blackouts";
    $this->payload = ['starts_at' => '2026-12-24T00:00:00-06:00', 'ends_at' => '2026-12-26T00:00:00-06:00', 'note' => 'Holiday'];
});

it('replays a matching retry with the stored blackout and 200', function () {
    $created = $this->postJson($this->path, $this->payload, ['Idempotency-Key' => 'holiday-2026'])->assertCreated()
        ->assertJsonPath('idempotency_key', 'holiday-2026');
    // Equivalent instants in another offset are the same payload.
    $retry = array_replace($this->payload, ['starts_at' => '2026-12-24T06:00:00Z', 'ends_at' => '2026-12-26T06:00:00Z']);
    $this->postJson($this->path, $retry, ['Idempotency-Key' => 'holiday-2026'])->assertOk()
        ->assertExactJson($created->json())->assertOpenApi('/resources/{resource}/blackouts', 'post');
    $this->assertDatabaseCount('blackouts', 1);
});

it('rejects key reuse with a different payload', function (array $changes) {
    $created = $this->postJson($this->path, $this->payload, ['Idempotency-Key' => 'holiday-2026'])->assertCreated();
    $this->postJson($this->path, array_replace($this->payload, $changes), ['Idempotency-Key' => 'holiday-2026'])
        ->assertStatus(422)->assertExactJson([
            'message' => 'Idempotency key has already been used with a different blackout payload.',
            'code' => 'idempotency_mismatch',
        ])->assertOpenApi('/resources/{resource}/blackouts', 'post');
    $this->getJson($this->path.listWindow())->assertExactJson([$created->json()]);
})->with([
    'start' => [['starts_at' => '2026-12-24T01:00:00-06:00']],
    'end' => [['ends_at' => '2026-12-27T00:00:00-06:00']],
    'note' => [['note' => 'Christmas']],
    'note removed' => [['note' => null]],
]);

it('validates the key and creates nothing for an invalid one', function (string $key) {
    $this->postJson($this->path, $this->payload, ['Idempotency-Key' => $key])
        ->assertUnprocessable()->assertJsonValidationErrors('Idempotency-Key');
    $this->assertDatabaseCount('blackouts', 0);
})->with(['', 'has space', str_repeat('a', 129), 'slash/key']);

it('scopes keys to the resource and frees a key when its blackout is deleted', function () {
    $other = Resource::factory()->create();
    $first = $this->postJson($this->path, $this->payload, ['Idempotency-Key' => 'shared'])->assertCreated();
    $this->postJson("/api/resources/{$other->id}/blackouts", $this->payload, ['Idempotency-Key' => 'shared'])->assertCreated();
    $this->deleteJson($this->path.'/'.$first->json('id'))->assertNoContent();
    $again = $this->postJson($this->path, $this->payload, ['Idempotency-Key' => 'shared'])->assertCreated();
    expect($again->json('id'))->not->toBe($first->json('id'));
});

it('keeps creating independent rows without a key', function () {
    $this->postJson($this->path, $this->payload)->assertCreated()->assertJsonPath('idempotency_key', null);
    $this->postJson($this->path, $this->payload)->assertCreated();
    $this->assertDatabaseCount('blackouts', 2);
});

it('enforces one row per resource and key in Postgres', function () {
    $this->postJson($this->path, $this->payload, ['Idempotency-Key' => 'unique'])->assertCreated();
    try {
        DB::transaction(fn () => DB::insert(
            "INSERT INTO blackouts (resource_id, during, idempotency_key) VALUES (?, '[2026-01-01T00:00:00Z,2026-01-02T00:00:00Z)', 'unique')",
            [$this->resource->id]));
        $this->fail('PostgreSQL must reject a duplicate key for the same resource.');
    } catch (QueryException $e) {
        expect($e->getCode())->toBe('23505');
    }
});

it('still replays on a deactivated resource', function () {
    $created = $this->postJson($this->path, $this->payload, ['Idempotency-Key' => 'before'])->assertCreated();
    $this->patchJson("/api/resources/{$this->resource->id}", ['active' => false])->assertOk();
    $this->postJson($this->path, $this->payload, ['Idempotency-Key' => 'before'])->assertOk()->assertExactJson($created->json());
    $this->postJson($this->path, $this->payload, ['Idempotency-Key' => 'after'])->assertConflict()->assertJsonPath('code', 'resource_inactive');
});
