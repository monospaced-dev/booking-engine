<?php

use App\Models\Booking;
use App\Models\Resource;
use App\Models\Tenant;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

const SERIES_CONFLICT = 'Requested times overlap existing bookings for one or more occurrences.';

beforeEach(function () {
    fakeDns();
    $this->stylist = Resource::factory()->create();
    $this->station = Resource::factory()->create();
    $this->withHeaders(apiKeyHeader());
});

/**
 * Weekly one-hour occurrences on the stylist, optionally with a 30-minute wash
 * station member at the same start, as a client would expand "every Tuesday".
 */
function weekly(Resource $stylist, int $count, string $first = '2027-01-05T16:00:00Z', ?Resource $station = null): array
{
    $occurrences = [];
    for ($i = 0; $i < $count; $i++) {
        $start = Carbon::parse($first)->addWeeks($i);
        $members = [['resource_id' => $stylist->id, 'starts_at' => $start->toIso8601String(), 'ends_at' => $start->copy()->addHour()->toIso8601String()]];
        if ($station !== null) {
            $members[] = ['resource_id' => $station->id, 'starts_at' => $start->toIso8601String(), 'ends_at' => $start->copy()->addMinutes(30)->toIso8601String()];
        }
        $occurrences[] = ['members' => $members];
    }

    return $occurrences;
}

it('books every occurrence as a confirmed group linked to the series', function () {
    $created = $this->postJson('/api/booking-series', [
        'metadata' => ['salon_ref' => 'standing-42'],
        'occurrences' => weekly($this->stylist, 3, '2027-01-05T10:00:00-06:00', $this->station),
    ])->assertCreated()->assertHeader('ETag', '"1"')
        ->assertJsonPath('status', 'active')->assertJsonPath('mode', 'partial')
        ->assertJsonPath('metadata.salon_ref', 'standing-42')
        ->assertJsonPath('occurrences.0.result', 'booked')->assertJsonPath('occurrences.0.conflicts', [])
        ->assertJsonPath('occurrences.0.booking_group.status', 'confirmed')
        ->assertJsonPath('occurrences.0.booking_group.members.0.starts_at', '2027-01-05T16:00:00+00:00')
        ->assertJsonPath('occurrences.2.booking_group.members.1.resource_id', $this->station->id)
        ->assertJsonPath('occurrences.2.booking_group.series_occurrence', 2)
        ->assertOpenApi('/booking-series', 'post');

    $id = $created->json('id');
    expect($created->json('occurrences.*.booking_group.series_id'))->toBe([$id, $id, $id])
        ->and($created->json('occurrences.*.occurrence'))->toBe([0, 1, 2]);
    expect(Booking::where('status', 'confirmed')->count())->toBe(6);

    $this->getJson("/api/booking-series/{$id}")->assertOk()->assertHeader('ETag', '"1"')
        ->assertExactJson($created->json())->assertOpenApi('/booking-series/{series}', 'get');
    $groupId = $created->json('occurrences.1.booking_group.id');
    $this->getJson("/api/booking-groups/{$groupId}")->assertOk()
        ->assertJsonPath('series_id', $id)->assertJsonPath('series_occurrence', 1)
        ->assertOpenApi('/booking-groups/{group}', 'get');
});

it('books what fits in partial mode and names the conflicting members', function () {
    // Week 2's station slot is taken; week 3's stylist slot is taken.
    $this->postJson("/api/resources/{$this->station->id}/bookings", ['starts_at' => '2027-01-12T16:15:00Z', 'ends_at' => '2027-01-12T16:45:00Z'])->assertCreated();
    $this->postJson("/api/resources/{$this->stylist->id}/bookings", ['starts_at' => '2027-01-19T16:30:00Z', 'ends_at' => '2027-01-19T17:30:00Z'])->assertCreated();

    $created = $this->postJson('/api/booking-series', ['occurrences' => weekly($this->stylist, 4, station: $this->station)])
        ->assertCreated()->assertOpenApi('/booking-series', 'post');

    expect($created->json('occurrences.*.result'))->toBe(['booked', 'conflict', 'conflict', 'booked'])
        ->and($created->json('occurrences.1.conflicts'))->toBe([['member' => 1, 'resource_id' => $this->station->id]])
        ->and($created->json('occurrences.2.conflicts'))->toBe([['member' => 0, 'resource_id' => $this->stylist->id]])
        ->and($created->json('occurrences.1.booking_group'))->toBeNull();
    // Two existing bookings plus two booked occurrences of two members each; nothing
    // from a conflicting occurrence is left half-written.
    expect(Booking::count())->toBe(6);
    $this->assertDatabaseCount('booking_groups', 2);
});

it('writes nothing when nothing fits in partial mode, or anything conflicts in all_or_nothing mode', function (string $mode, int $taken) {
    for ($week = 0; $week < $taken; $week++) {
        $start = Carbon::parse('2027-01-05T16:00:00Z')->addWeeks($week);
        $this->postJson("/api/resources/{$this->stylist->id}/bookings", ['starts_at' => $start->toIso8601String(), 'ends_at' => $start->copy()->addHour()->toIso8601String()])->assertCreated();
    }

    $response = $this->postJson('/api/booking-series', ['mode' => $mode, 'occurrences' => weekly($this->stylist, 3)])
        ->assertConflict()->assertJsonPath('code', 'booking_conflict')->assertJsonPath('message', SERIES_CONFLICT)
        ->assertOpenApi('/booking-series', 'post');
    $expected = array_map(fn ($o) => ['occurrence' => $o, 'conflicts' => [['member' => 0, 'resource_id' => $this->stylist->id]]], range(0, $taken - 1));
    expect($response->json('occurrences'))->toBe($expected);
    $this->assertDatabaseCount('booking_series', 0);
    $this->assertDatabaseCount('booking_groups', 0);
    expect(Booking::count())->toBe($taken);
})->with([
    'partial, all taken' => ['partial', 3],
    'all_or_nothing, one taken' => ['all_or_nothing', 1],
]);

it('validates the series without writing anything', function (string $case, string $field) {
    $occurrences = weekly($this->stylist, 2, station: $this->station);
    $payload = match ($case) {
        'missing' => [],
        'empty' => ['occurrences' => []],
        'too many' => ['occurrences' => weekly($this->stylist, 53)],
        'bad mode' => ['mode' => 'some', 'occurrences' => $occurrences],
        'no members' => ['occurrences' => [['members' => []]]],
        'naive start' => ['occurrences' => [['members' => [array_replace($occurrences[0]['members'][0], ['starts_at' => '2027-01-05T10:00:00'])]]]],
        'nested metadata' => ['occurrences' => [['members' => [array_replace($occurrences[0]['members'][0], ['metadata' => ['a' => ['b' => 1]]])]]]],
        'nested series metadata' => ['metadata' => ['a' => ['b' => 1]], 'occurrences' => $occurrences],
        'longer than 366 days' => ['occurrences' => [$occurrences[0], weekly($this->stylist, 1, '2028-01-06T16:00:00Z')[0]]],
        'occurrences overlap' => ['occurrences' => [$occurrences[0], $occurrences[0]]],
    };
    $this->postJson('/api/booking-series', $payload)->assertUnprocessable()
        ->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors($field)
        ->assertOpenApi('/booking-series', 'post');
    $this->assertDatabaseCount('booking_series', 0);
    expect(Booking::count())->toBe(0);
})->with([
    ['missing', 'occurrences'],
    ['empty', 'occurrences'],
    ['too many', 'occurrences'],
    ['bad mode', 'mode'],
    ['no members', 'occurrences.0.members'],
    ['naive start', 'occurrences.0.members.0.starts_at'],
    ['nested metadata', 'occurrences.0.members.0.metadata'],
    ['nested series metadata', 'metadata'],
    ['longer than 366 days', 'occurrences'],
    ['occurrences overlap', 'occurrences.1.members.0.starts_at'],
]);

it('rejects resources from another tenant as unknown', function () {
    $foreign = Resource::factory()->create(['tenant_id' => Tenant::create(['name' => 'other'])->id]);
    $occurrences = weekly($this->stylist, 2);
    $occurrences[1]['members'][0]['resource_id'] = $foreign->id;

    $this->postJson('/api/booking-series', ['occurrences' => $occurrences])->assertUnprocessable()
        ->assertJsonValidationErrors('occurrences.1.members.0.resource_id');
    $this->assertDatabaseCount('booking_series', 0);
});

it('refuses a series on a deactivated resource', function () {
    $this->patchJson("/api/resources/{$this->station->id}", ['active' => false])->assertOk();

    $this->postJson('/api/booking-series', ['occurrences' => weekly($this->stylist, 2, station: $this->station)])
        ->assertConflict()->assertJsonPath('code', 'resource_inactive')->assertOpenApi('/booking-series', 'post');
    $this->assertDatabaseCount('booking_series', 0);
});

it('replays a matching retry, conflicts included, and rejects a changed payload for the same key', function () {
    $this->postJson("/api/resources/{$this->stylist->id}/bookings", ['starts_at' => '2027-01-12T16:00:00Z', 'ends_at' => '2027-01-12T17:00:00Z'])->assertCreated();
    $payload = ['metadata' => ['salon_ref' => 'standing-42'], 'occurrences' => weekly($this->stylist, 3)];
    $key = ['Idempotency-Key' => 'series-1'];

    $created = $this->postJson('/api/booking-series', $payload, $key)->assertCreated();
    // The blocking booking is gone, but a replay still reports what happened.
    DB::table('bookings')->whereNull('group_id')->update(['status' => 'cancelled', 'cancelled_at' => now()]);
    $this->postJson('/api/booking-series', $payload, $key)->assertOk()
        ->assertExactJson($created->json())->assertOpenApi('/booking-series', 'post');

    $changed = $payload;
    $changed['metadata']['salon_ref'] = 'standing-43';
    $this->postJson('/api/booking-series', $changed, $key)->assertUnprocessable()
        ->assertJsonPath('code', 'idempotency_mismatch')->assertOpenApi('/booking-series', 'post');
    $this->assertDatabaseCount('booking_series', 1);
});

it('cancels from an occurrence on and leaves earlier ones booked', function () {
    $series = $this->postJson('/api/booking-series', ['occurrences' => weekly($this->stylist, 4, station: $this->station)])->assertCreated();
    $uri = '/api/booking-series/'.$series->json('id');

    $this->deleteJson($uri.'?from_occurrence=2', [], ['If-Match' => '"1"'])->assertNoContent()
        ->assertOpenApi('/booking-series/{series}', 'delete');

    $after = $this->getJson($uri)->assertOk()->assertHeader('ETag', '"2"')->assertJsonPath('status', 'active');
    expect($after->json('occurrences.*.booking_group.status'))->toBe(['confirmed', 'confirmed', 'cancelled', 'cancelled']);
    // The freed slots can be booked again.
    $this->postJson("/api/resources/{$this->stylist->id}/bookings", ['starts_at' => '2027-01-19T16:00:00Z', 'ends_at' => '2027-01-19T17:00:00Z'])->assertCreated();

    // Stale If-Match changes nothing; cancelling everything again is a no-op.
    $this->deleteJson($uri, [], ['If-Match' => '"1"'])->assertStatus(412)->assertOpenApi('/booking-series/{series}', 'delete');
    $this->deleteJson($uri.'?from_occurrence=0')->assertNoContent();
    $this->getJson($uri)->assertJsonPath('status', 'cancelled')->assertHeader('ETag', '"3"');
    $this->deleteJson($uri.'?from_occurrence=0')->assertNoContent();
    $this->getJson($uri)->assertHeader('ETag', '"3"');
    $this->deleteJson($uri.'?from_occurrence=-1')->assertUnprocessable()->assertOpenApi('/booking-series/{series}', 'delete');
});

it('cancels only occurrences that have not started when no point is given', function () {
    // Two visits in the past, two still to come.
    $first = Carbon::now()->utc()->startOfHour()->addHour()->subWeeks(2);
    $series = $this->postJson('/api/booking-series', ['occurrences' => weekly($this->stylist, 4, $first->toIso8601String())])->assertCreated();
    $uri = '/api/booking-series/'.$series->json('id');

    $this->deleteJson($uri)->assertNoContent();

    expect($this->getJson($uri)->json('occurrences.*.booking_group.status'))->toBe(['confirmed', 'confirmed', 'cancelled', 'cancelled']);
});

it('keeps single occurrences changeable through their group', function () {
    $series = $this->postJson('/api/booking-series', ['occurrences' => weekly($this->stylist, 2)])->assertCreated();
    $group = $series->json('occurrences.0.booking_group');

    $this->patchJson("/api/booking-groups/{$group['id']}", ['members' => [
        ['booking_id' => $group['members'][0]['id'], 'starts_at' => '2027-01-06T16:00:00Z', 'ends_at' => '2027-01-06T17:00:00Z'],
    ]], ['If-Match' => '"1"'])->assertOk()->assertJsonPath('series_id', $series->json('id'));
    $this->deleteJson('/api/booking-groups/'.$series->json('occurrences.1.booking_group.id'))->assertNoContent();

    $after = $this->getJson('/api/booking-series/'.$series->json('id'))->assertOk()->assertJsonPath('status', 'active');
    expect($after->json('occurrences.0.booking_group.members.0.starts_at'))->toBe('2027-01-06T16:00:00+00:00')
        ->and($after->json('occurrences.1.booking_group.status'))->toBe('cancelled');
});

it('records one webhook event per series action', function () {
    registerWebhook(['booking_series.created', 'booking_series.cancelled', 'booking_group.created']);
    $series = $this->postJson('/api/booking-series', ['occurrences' => weekly($this->stylist, 3)])->assertCreated();
    $this->deleteJson('/api/booking-series/'.$series->json('id').'?from_occurrence=1')->assertNoContent();

    $events = webhookEvents();
    expect(array_column($events, 'type'))->toBe(['booking_series.created', 'booking_series.cancelled'])
        ->and(array_column($events[0]['data']['booking_series']['occurrences'], 'occurrence'))->toBe([0, 1, 2])
        ->and(array_column($events[1]['data']['booking_series']['occurrences'], 'occurrence'))->toBe([1, 2])
        ->and($events[1]['data']['booking_series']['occurrences'][0]['booking_group']['status'])->toBe('cancelled')
        ->and($events[1]['data']['booking_series']['occurrences'][0]['booking_group']['series_id'])->toBe($series->json('id'));
});

it('keeps series tenant scoped', function () {
    $series = $this->postJson('/api/booking-series', ['occurrences' => weekly($this->stylist, 1)])->assertCreated();
    $uri = '/api/booking-series/'.$series->json('id');
    $foreign = apiKeyHeader(Tenant::create(['name' => 'other'])->id);

    $this->getJson($uri, $foreign)->assertNotFound()->assertJsonPath('code', 'not_found');
    $this->deleteJson($uri, [], $foreign)->assertNotFound();
    $this->getJson($uri)->assertOk()->assertJsonPath('status', 'active');
});
