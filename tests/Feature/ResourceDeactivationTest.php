<?php

use App\Models\Resource;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->resource = Resource::factory()->create();
    $this->withHeaders(apiKeyHeader());
    $this->uri = "/api/resources/{$this->resource->id}";
    $this->slot = ['starts_at' => '2026-10-01T09:00:00Z', 'ends_at' => '2026-10-01T10:00:00Z'];
});

it('shows a resource and deactivates and reactivates it idempotently', function () {
    $this->getJson($this->uri)->assertOk()->assertExactJson([
        'id' => $this->resource->id, 'external_type' => $this->resource->external_type,
        'external_id' => (string) $this->resource->external_id, 'active' => true, 'deactivated_at' => null,
    ])->assertOpenApi('/resources/{resource}', 'get');

    $off = $this->patchJson($this->uri, ['active' => false])->assertOk()->assertJsonPath('active', false)
        ->assertOpenApi('/resources/{resource}', 'patch');
    expect($off->json('deactivated_at'))->toMatch('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\+00:00$/');
    $this->patchJson($this->uri, ['active' => false])->assertOk()->assertJsonPath('deactivated_at', $off->json('deactivated_at'));
    $this->getJson($this->uri)->assertJsonPath('active', false);

    $this->patchJson($this->uri, ['active' => true])->assertOk()->assertJsonPath('active', true)->assertJsonPath('deactivated_at', null);
    $this->postJson($this->uri.'/bookings', $this->slot)->assertCreated();
});

it('validates the active flag', function (array $payload) {
    $this->patchJson($this->uri, $payload)->assertUnprocessable()->assertJsonValidationErrors('active')
        ->assertOpenApi('/resources/{resource}', 'patch');
    $this->assertDatabaseHas('resources', ['id' => $this->resource->id, 'deactivated_at' => null]);
})->with([[[]], [['active' => 'nope']], [['active' => null]], [['active' => ['x']]]]);

it('returns a deactivated resource from find-or-create without reactivating it', function () {
    $this->patchJson($this->uri, ['active' => false])->assertOk();
    $this->postJson('/api/resources', ['external_type' => $this->resource->external_type, 'external_id' => $this->resource->external_id])
        ->assertOk()->assertJsonPath('id', $this->resource->id)->assertJsonPath('active', false)->assertJsonPath('created', false);
    expect($this->resource->fresh()->deactivated_at)->not->toBeNull();
});

it('refuses new busy time on a deactivated resource without writing', function () {
    $hold = $this->postJson($this->uri.'/bookings', ['starts_at' => '2026-10-02T09:00:00Z', 'ends_at' => '2026-10-02T10:00:00Z', 'hold_seconds' => 900])->assertCreated();
    $booking = $this->postJson($this->uri.'/bookings', $this->slot, ['Idempotency-Key' => 'before'])->assertCreated();
    $this->patchJson($this->uri, ['active' => false])->assertOk();
    $before = DB::table('bookings')->orderBy('id')->get()->toJson();

    $this->postJson($this->uri.'/bookings', ['starts_at' => '2026-10-03T09:00:00Z', 'ends_at' => '2026-10-03T10:00:00Z'])
        ->assertConflict()->assertExactJson(['message' => 'Resource is deactivated.', 'code' => 'resource_inactive'])
        ->assertOpenApi('/resources/{resource}/bookings', 'post');
    $this->patchJson($this->uri.'/bookings/'.$booking->json('id'), ['starts_at' => '2026-10-01T11:00:00Z', 'ends_at' => '2026-10-01T12:00:00Z'], ['If-Match' => '"1"'])
        ->assertConflict()->assertJsonPath('code', 'resource_inactive')
        ->assertOpenApi('/resources/{resource}/bookings/{booking}', 'patch');
    $this->postJson($this->uri.'/bookings/'.$hold->json('id').'/confirm')
        ->assertConflict()->assertJsonPath('code', 'resource_inactive')
        ->assertOpenApi('/resources/{resource}/bookings/{booking}/confirm', 'post');
    $this->postJson($this->uri.'/blackouts', ['starts_at' => '2026-10-04T00:00:00Z', 'ends_at' => '2026-10-05T00:00:00Z'])
        ->assertConflict()->assertJsonPath('code', 'resource_inactive')
        ->assertOpenApi('/resources/{resource}/blackouts', 'post');

    expect(DB::table('bookings')->orderBy('id')->get()->toJson())->toBe($before);
    $this->assertDatabaseCount('blackouts', 0);
});

it('keeps reads, replays, confirmed retries and cancellations working while deactivated', function () {
    $booking = $this->postJson($this->uri.'/bookings', $this->slot, ['Idempotency-Key' => 'before'])->assertCreated();
    $hold = $this->postJson($this->uri.'/bookings', ['starts_at' => '2026-10-02T09:00:00Z', 'ends_at' => '2026-10-02T10:00:00Z', 'hold_seconds' => 900])->assertCreated();
    $confirmed = $this->postJson($this->uri.'/bookings/'.$hold->json('id').'/confirm')->assertOk();
    $blackout = $this->postJson($this->uri.'/blackouts', ['starts_at' => '2026-10-04T00:00:00Z', 'ends_at' => '2026-10-05T00:00:00Z'])->assertCreated();
    $this->patchJson($this->uri, ['active' => false])->assertOk();

    $this->postJson($this->uri.'/bookings', $this->slot, ['Idempotency-Key' => 'before'])->assertOk()->assertExactJson($booking->json());
    $this->postJson($this->uri.'/bookings/'.$hold->json('id').'/confirm')->assertOk()->assertExactJson($confirmed->json());
    $this->getJson($this->uri.'/bookings'.listWindow())->assertOk()->assertJsonCount(2);
    $this->getJson($this->uri.'/blackouts'.listWindow())->assertOk()->assertJsonCount(1);
    $this->getJson($this->uri.'/busy'.listWindow('2026-10-01T00:00:00Z', '2026-10-06T00:00:00Z'))->assertOk()->assertJsonCount(3);

    $this->deleteJson($this->uri.'/bookings/'.$booking->json('id'))->assertNoContent();
    $this->deleteJson($this->uri.'/blackouts/'.$blackout->json('id'))->assertNoContent();
    $this->assertDatabaseHas('bookings', ['id' => $booking->json('id'), 'status' => 'cancelled']);
});

it('keeps deactivation tenant scoped', function () {
    $other = Tenant::create(['name' => 'other']);
    $this->patchJson($this->uri, ['active' => false], apiKeyHeader($other->id))->assertNotFound()->assertJsonPath('code', 'not_found');
    $this->getJson($this->uri, apiKeyHeader($other->id))->assertNotFound();
    $this->assertDatabaseHas('resources', ['id' => $this->resource->id, 'deactivated_at' => null]);
});
