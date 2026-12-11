<?php

use App\Models\Resource;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->ana = Resource::factory()->create();
    $this->ben = Resource::factory()->create();
    $this->cleo = Resource::factory()->create();
    $this->withHeaders(apiKeyHeader());
    $this->day = ['from' => '2026-12-18T00:00:00-06:00', 'to' => '2026-12-19T00:00:00-06:00'];
});

function searchBook(Resource $resource, string $start, string $end, array $extra = []): int
{
    return test()->postJson("/api/resources/{$resource->id}/bookings", ['starts_at' => $start, 'ends_at' => $end] + $extra)
        ->assertCreated()->json('id');
}

it('returns every requested resource in request order, empty lists included', function () {
    $late = searchBook($this->ana, '2026-12-18T15:00:00-06:00', '2026-12-18T16:00:00-06:00');
    $early = searchBook($this->ana, '2026-12-18T09:00:00-06:00', '2026-12-18T10:00:00-06:00');
    $ben = searchBook($this->ben, '2026-12-18T11:00:00-06:00', '2026-12-18T12:00:00-06:00');

    $response = $this->postJson('/api/bookings/search', ['resource_ids' => [$this->ben->id, $this->cleo->id, $this->ana->id, $this->ben->id]] + $this->day)
        ->assertOk()->assertOpenApi('/bookings/search', 'post');
    expect(array_keys($response->json('bookings')))->toBe([$this->ben->id, $this->cleo->id, $this->ana->id])
        ->and($response->json('bookings.'.$this->ana->id.'.*.id'))->toBe([$early, $late])
        ->and($response->json('bookings.'.$this->ben->id.'.*.id'))->toBe([$ben])
        ->and($response->json('bookings.'.$this->cleo->id))->toBe([]);

    // Each object matches what the single-resource list returns.
    $single = $this->getJson("/api/resources/{$this->ana->id}/bookings?".http_build_query($this->day))->json();
    expect($response->json('bookings.'.$this->ana->id))->toBe($single);
});

it('returns overlapping bookings unclipped with half-open window bounds', function () {
    $overnight = searchBook($this->ana, '2026-12-17T23:00:00-06:00', '2026-12-18T01:00:00-06:00');
    searchBook($this->ben, '2026-12-17T22:00:00-06:00', '2026-12-18T00:00:00-06:00'); // ends exactly at from
    searchBook($this->ben, '2026-12-19T00:00:00-06:00', '2026-12-19T01:00:00-06:00'); // starts exactly at to

    $response = $this->postJson('/api/bookings/search', ['resource_ids' => [$this->ana->id, $this->ben->id]] + $this->day)->assertOk();
    expect($response->json('bookings.'.$this->ana->id.'.*.id'))->toBe([$overnight])
        ->and($response->json('bookings.'.$this->ben->id))->toBe([])
        ->and($response->json('bookings.'.$this->ana->id.'.0.starts_at'))->toBe('2026-12-18T05:00:00+00:00');
});

it('leaves out expired holds always and cancelled bookings unless asked', function () {
    $kept = searchBook($this->ana, '2026-12-18T09:00:00-06:00', '2026-12-18T10:00:00-06:00');
    $cancelled = searchBook($this->ana, '2026-12-18T10:00:00-06:00', '2026-12-18T11:00:00-06:00');
    $this->deleteJson("/api/resources/{$this->ana->id}/bookings/{$cancelled}")->assertNoContent();
    $expired = searchBook($this->ana, '2026-12-18T12:00:00-06:00', '2026-12-18T13:00:00-06:00', ['hold_seconds' => 60]);
    DB::update('UPDATE bookings SET expires_at = now() WHERE id = ?', [$expired]);
    $held = searchBook($this->ana, '2026-12-18T14:00:00-06:00', '2026-12-18T15:00:00-06:00', ['hold_seconds' => 600]);

    $ids = fn (array $extra) => $this->postJson('/api/bookings/search', ['resource_ids' => [$this->ana->id]] + $this->day + $extra)
        ->assertOk()->assertOpenApi('/bookings/search', 'post')->json('bookings.'.$this->ana->id.'.*.id');
    expect($ids([]))->toBe([$kept, $held])
        ->and($ids(['include_cancelled' => false]))->toBe([$kept, $held])
        ->and($ids(['include_cancelled' => true]))->toBe([$kept, $cancelled, $held]);
});

it('includes booking group members with their group_id', function () {
    $group = $this->postJson('/api/booking-groups', ['members' => [
        ['resource_id' => $this->ana->id, 'starts_at' => '2026-12-18T10:00:00-06:00', 'ends_at' => '2026-12-18T11:00:00-06:00'],
        ['resource_id' => $this->ben->id, 'starts_at' => '2026-12-18T10:00:00-06:00', 'ends_at' => '2026-12-18T11:00:00-06:00'],
    ]])->assertCreated();
    $response = $this->postJson('/api/bookings/search', ['resource_ids' => [$this->ana->id, $this->ben->id]] + $this->day)->assertOk();
    expect($response->json('bookings.'.$this->ana->id.'.0.group_id'))->toBe($group->json('id'))
        ->and($response->json('bookings.'.$this->ben->id.'.0.group_id'))->toBe($group->json('id'));
});

it('rejects the whole request when any resource is unknown or foreign', function () {
    $foreign = Resource::factory()->create(['tenant_id' => Tenant::create(['name' => 'other'])->id]);
    $this->postJson('/api/bookings/search', ['resource_ids' => [$this->ana->id, $foreign->id, 999999]] + $this->day)
        ->assertUnprocessable()->assertJsonPath('code', 'validation_failed')
        ->assertJsonPath('errors.resource_ids.0', "Unknown resource IDs: {$foreign->id}, 999999.")
        ->assertJsonMissingPath('bookings')->assertOpenApi('/bookings/search', 'post');
});

it('validates ids and the window', function (string $case, string $field) {
    $payload = match ($case) {
        'missing ids' => $this->day,
        'empty ids' => ['resource_ids' => []] + $this->day,
        'too many ids' => ['resource_ids' => range(1, 101)] + $this->day,
        'string id' => ['resource_ids' => ['stylist']] + $this->day,
        'missing window' => ['resource_ids' => [$this->ana->id]],
        'naive from' => ['resource_ids' => [$this->ana->id], 'from' => '2026-12-18T00:00:00', 'to' => $this->day['to']],
        'reversed' => ['resource_ids' => [$this->ana->id], 'from' => $this->day['to'], 'to' => $this->day['from']],
        'over 366 days' => ['resource_ids' => [$this->ana->id], 'from' => '2026-01-01T00:00:00Z', 'to' => '2027-01-02T00:00:01Z'],
        'bad flag' => ['resource_ids' => [$this->ana->id], 'include_cancelled' => 'maybe'] + $this->day,
    };
    $this->postJson('/api/bookings/search', $payload)->assertUnprocessable()
        ->assertJsonValidationErrors($field)->assertOpenApi('/bookings/search', 'post');
})->with([
    ['missing ids', 'resource_ids'], ['empty ids', 'resource_ids'], ['too many ids', 'resource_ids'],
    ['string id', 'resource_ids.0'], ['missing window', 'from'], ['naive from', 'from'],
    ['reversed', 'to'], ['over 366 days', 'to'], ['bad flag', 'include_cancelled'],
]);
