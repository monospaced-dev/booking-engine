<?php

use App\Actions\CreateBooking;
use App\Models\Resource;
use App\Models\Tenant;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->ana = Resource::factory()->create();
    $this->ben = Resource::factory()->create();
    $this->withHeaders(apiKeyHeader());
});

function lookupBook(Resource $resource, string $day, array $extra = [], array $headers = []): array
{
    return test()->postJson("/api/resources/{$resource->id}/bookings",
        ['starts_at' => "{$day}T16:00:00Z", 'ends_at' => "{$day}T17:00:00Z"] + $extra, $headers)->assertCreated()->json();
}

it('finds bookings by idempotency key across resources, newest first', function () {
    $first = lookupBook($this->ana, '2026-12-18', [], ['Idempotency-Key' => 'appt-1001']);
    $second = lookupBook($this->ben, '2026-12-18', [], ['Idempotency-Key' => 'appt-1001']);
    lookupBook($this->ana, '2026-12-19', [], ['Idempotency-Key' => 'appt-1002']);

    $this->getJson('/api/bookings/lookup?idempotency_key=appt-1001')->assertOk()
        ->assertJsonPath('bookings.*.id', [$second['id'], $first['id']])->assertJsonPath('has_more', false)
        ->assertOpenApi('/bookings/lookup', 'get');
    $this->getJson("/api/bookings/lookup?idempotency_key=appt-1001&resource_id={$this->ana->id}")->assertOk()
        ->assertJsonPath('bookings.*.id', [$first['id']]);
    $this->getJson('/api/bookings/lookup?idempotency_key=nothing-here')->assertOk()
        ->assertExactJson(['bookings' => [], 'has_more' => false]);
});

it('returns the members of a group created with that key', function () {
    $group = $this->postJson('/api/booking-groups', ['members' => [
        ['resource_id' => $this->ana->id, 'starts_at' => '2026-12-18T16:00:00Z', 'ends_at' => '2026-12-18T17:00:00Z'],
        ['resource_id' => $this->ben->id, 'starts_at' => '2026-12-18T16:00:00Z', 'ends_at' => '2026-12-18T17:00:00Z'],
    ]], ['Idempotency-Key' => 'checkout-77'])->assertCreated();

    $found = $this->getJson('/api/bookings/lookup?idempotency_key=checkout-77')->assertOk()
        ->assertOpenApi('/bookings/lookup', 'get')->json('bookings');
    expect(collect($found)->pluck('id')->sort()->values()->all())->toBe(collect($group->json('members'))->pluck('id')->sort()->values()->all())
        ->and(collect($found)->pluck('group_id')->unique()->all())->toBe([$group->json('id')]);
});

it('finds bookings by a metadata pair, matching string and integer values', function () {
    $intRef = lookupBook($this->ana, '2026-12-18', ['metadata' => ['appointment_id' => 1001]]);
    $strRef = lookupBook($this->ben, '2026-12-18', ['metadata' => ['ticket' => '1001']]);
    lookupBook($this->ana, '2026-12-19', ['metadata' => ['appointment_id' => 1002, 'ticket' => 'A-7']]);

    $this->getJson('/api/bookings/lookup?metadata_key=appointment_id&metadata_value=1001')->assertOk()
        ->assertJsonPath('bookings.*.id', [$intRef['id']])->assertOpenApi('/bookings/lookup', 'get');
    $this->getJson('/api/bookings/lookup?metadata_key=ticket&metadata_value=1001')->assertOk()
        ->assertJsonPath('bookings.*.id', [$strRef['id']]);
    $this->getJson('/api/bookings/lookup?metadata_key=ticket&metadata_value=A-7')->assertOk()->assertJsonCount(1, 'bookings');
    $this->getJson('/api/bookings/lookup?metadata_key=appointment_id&metadata_value=01001')->assertOk()->assertJsonCount(0, 'bookings');
});

it('includes cancelled bookings and leaves out expired holds', function () {
    $cancelled = lookupBook($this->ana, '2026-12-18', ['metadata' => ['appointment_id' => 5]]);
    $this->deleteJson("/api/resources/{$this->ana->id}/bookings/{$cancelled['id']}")->assertNoContent();
    $expired = lookupBook($this->ana, '2026-12-19', ['metadata' => ['appointment_id' => 5], 'hold_seconds' => 60]);
    DB::update('UPDATE bookings SET expires_at = now() WHERE id = ?', [$expired['id']]);
    $live = lookupBook($this->ana, '2026-12-20', ['metadata' => ['appointment_id' => 5], 'hold_seconds' => 600]);

    $this->getJson('/api/bookings/lookup?metadata_key=appointment_id&metadata_value=5')->assertOk()
        ->assertJsonPath('bookings.*.id', [$live['id'], $cancelled['id']])
        ->assertJsonPath('bookings.1.status', 'cancelled');
});

it('stays inside the tenant', function () {
    $other = Tenant::create(['name' => 'other']);
    $foreign = Resource::factory()->create(['tenant_id' => $other->id]);
    $this->postJson("/api/resources/{$foreign->id}/bookings", ['starts_at' => '2026-12-18T16:00:00Z', 'ends_at' => '2026-12-18T17:00:00Z'],
        apiKeyHeader($other->id) + ['Idempotency-Key' => 'appt-1001'])->assertCreated();
    $mine = lookupBook($this->ana, '2026-12-18', [], ['Idempotency-Key' => 'appt-1001']);

    $this->getJson('/api/bookings/lookup?idempotency_key=appt-1001')->assertOk()->assertJsonPath('bookings.*.id', [$mine['id']]);
    $this->getJson("/api/bookings/lookup?idempotency_key=appt-1001&resource_id={$foreign->id}")->assertUnprocessable()
        ->assertJsonValidationErrors(['resource_id' => 'Unknown resource.'])->assertOpenApi('/bookings/lookup', 'get');
});

it('caps results at 100 and reports has_more', function () {
    $create = app(CreateBooking::class);
    foreach (range(0, 100) as $i) {
        $start = Carbon::parse('2027-01-01T00:00:00Z')->addHours($i);
        $create->handle($this->ana->id, $this->ana->external_type, $this->ana->external_id, $start, $start->copy()->addMinutes(30), ['batch' => 'import-1']);
    }
    $this->getJson('/api/bookings/lookup?metadata_key=batch&metadata_value=import-1')->assertOk()
        ->assertJsonCount(100, 'bookings')->assertJsonPath('has_more', true)->assertOpenApi('/bookings/lookup', 'get');
});

it('requires exactly one way of looking up', function (string $query, string $field) {
    $this->getJson("/api/bookings/lookup?{$query}")->assertUnprocessable()
        ->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors($field)
        ->assertOpenApi('/bookings/lookup', 'get');
})->with([
    'nothing' => ['', 'idempotency_key'],
    'both kinds' => ['idempotency_key=a&metadata_key=b&metadata_value=c', 'idempotency_key'],
    'key without value' => ['metadata_key=appointment_id', 'metadata_value'],
    'value without key' => ['metadata_value=1001', 'metadata_key'],
    'bad idempotency key' => ['idempotency_key=has%20space', 'idempotency_key'],
    'bad metadata key' => ['metadata_key=a-b&metadata_value=1', 'metadata_key'],
    'bad resource id' => ['idempotency_key=a&resource_id=abc', 'resource_id'],
]);
