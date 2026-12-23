<?php

use App\Models\Booking;
use App\Models\Resource;
use Illuminate\Support\Facades\DB;

const BLACKED_OUT = 'Requested time overlaps a blackout for this resource.';

beforeEach(function () {
    fakeDns();
    $this->stylist = Resource::factory()->create();
    $this->chair = Resource::factory()->create();
    $this->withHeaders(apiKeyHeader());
    $this->path = "/api/resources/{$this->stylist->id}/bookings";
});

/** Black out a UTC time range on a resource, 21:00-23:00 on 18 December by default. */
function blackOut(Resource $resource, string $from = '2026-12-18T21:00:00Z', string $to = '2026-12-18T23:00:00Z'): void
{
    test()->postJson("/api/resources/{$resource->id}/blackouts", ['starts_at' => $from, 'ends_at' => $to])->assertCreated();
}

/** An hour starting at the given UTC time. */
function hourFrom(string $start, array $extra = []): array
{
    return ['starts_at' => $start, 'ends_at' => date('Y-m-d\TH:i:s\Z', strtotime($start) + 3600)] + $extra;
}

it('still books over a blackout unless asked not to', function (array $flag) {
    blackOut($this->stylist);
    $this->postJson($this->path, hourFrom('2026-12-18T21:00:00Z', $flag))->assertCreated();
})->with(['omitted' => [[]], 'false' => [['reject_blackouts' => false]]]);

it('refuses a booking or hold inside a blackout and leaves nothing behind', function (array $extra) {
    registerWebhook();
    blackOut($this->stylist);

    $this->postJson($this->path, hourFrom('2026-12-18T22:30:00Z', ['reject_blackouts' => true] + $extra))->assertConflict()
        ->assertExactJson(['message' => BLACKED_OUT, 'code' => 'blackout_conflict'])
        ->assertOpenApi('/resources/{resource}/bookings', 'post');
    $this->assertDatabaseCount('bookings', 0);
    expect(webhookEvents())->toBe([]);
})->with(['confirmed' => [[]], 'held' => [['hold_seconds' => 600]]]);

it('allows times next to a blackout and blackouts on other resources', function () {
    blackOut($this->stylist);
    blackOut($this->chair, '2026-12-18T00:00:00Z', '2026-12-19T00:00:00Z');

    $this->postJson($this->path, hourFrom('2026-12-18T20:00:00Z', ['reject_blackouts' => true]))->assertCreated();
    $this->postJson($this->path, hourFrom('2026-12-18T23:00:00Z', ['reject_blackouts' => true]))->assertCreated();
});

it('reports booking_conflict when the time overlaps a booking and a blackout', function () {
    $this->postJson($this->path, hourFrom('2026-12-18T21:00:00Z'))->assertCreated();
    blackOut($this->stylist);

    $this->postJson($this->path, hourFrom('2026-12-18T21:00:00Z', ['reject_blackouts' => true]))
        ->assertConflict()->assertJsonPath('code', 'booking_conflict');
});

it('replays the original booking after a blackout is added, and frees the key when refused', function () {
    $payload = hourFrom('2026-12-18T21:00:00Z', ['reject_blackouts' => true]);
    $id = $this->postJson($this->path, $payload, ['Idempotency-Key' => 'appt-1'])->assertCreated()->json('id');
    blackOut($this->stylist);
    $this->postJson($this->path, $payload, ['Idempotency-Key' => 'appt-1'])->assertOk()->assertJsonPath('id', $id);

    $this->postJson($this->path, hourFrom('2026-12-18T22:00:00Z', ['reject_blackouts' => true]), ['Idempotency-Key' => 'appt-2'])->assertConflict();
    $this->postJson($this->path, hourFrom('2026-12-18T23:00:00Z', ['reject_blackouts' => true]), ['Idempotency-Key' => 'appt-2'])->assertCreated();
});

it('confirms a hold when a blackout was added after it was taken', function () {
    $id = $this->postJson($this->path, hourFrom('2026-12-18T21:00:00Z', ['hold_seconds' => 600, 'reject_blackouts' => true]))->assertCreated()->json('id');
    blackOut($this->stylist);

    $this->postJson("{$this->path}/{$id}/confirm")->assertOk()->assertJsonPath('status', 'confirmed');
});

it('checks the new time when rescheduling a booking', function () {
    blackOut($this->stylist);
    $id = $this->postJson($this->path, hourFrom('2026-12-18T15:00:00Z'))->assertCreated()->json('id');
    $into = hourFrom('2026-12-18T21:30:00Z');

    $this->patchJson("{$this->path}/{$id}", $into + ['reject_blackouts' => true], ['If-Match' => '"9"'])->assertStatus(412);
    $this->patchJson("{$this->path}/{$id}", $into + ['reject_blackouts' => true], ['If-Match' => '"1"'])->assertConflict()
        ->assertExactJson(['message' => BLACKED_OUT, 'code' => 'blackout_conflict'])
        ->assertOpenApi('/resources/{resource}/bookings/{booking}', 'patch');
    $this->getJson("{$this->path}/{$id}")->assertJsonPath('lock_version', 1)->assertJsonPath('starts_at', '2026-12-18T15:00:00+00:00');

    $this->patchJson("{$this->path}/{$id}", $into, ['If-Match' => '"1"'])->assertOk();
});

it('refuses a whole group and names every member that clashes', function () {
    registerWebhook();
    $third = Resource::factory()->create();
    blackOut($this->stylist);
    $members = array_map(fn (Resource $r) => hourFrom('2026-12-18T21:00:00Z', ['resource_id' => $r->id]), [$this->chair, $this->stylist, $third]);
    $blackout = ['member' => 1, 'resource_id' => $this->stylist->id, 'reason' => 'blackout'];

    $message = 'Requested time overlaps a blackout for one or more members.';
    $this->postJson('/api/booking-groups', ['members' => $members, 'reject_blackouts' => true])->assertConflict()
        ->assertExactJson(['message' => $message, 'error' => $message, 'code' => 'blackout_conflict', 'conflicts' => [$blackout]])
        ->assertOpenApi('/booking-groups', 'post');
    $this->assertDatabaseCount('bookings', 0);
    $this->assertDatabaseCount('booking_groups', 0);
    expect(webhookEvents())->toBe([]);

    // A booking clash elsewhere in the group: both are named, and the booking decides the code.
    $this->postJson("/api/resources/{$third->id}/bookings", hourFrom('2026-12-18T21:00:00Z'))->assertCreated();
    $this->postJson('/api/booking-groups', ['members' => $members, 'reject_blackouts' => true])->assertConflict()
        ->assertJsonPath('code', 'booking_conflict')
        ->assertJsonPath('conflicts', [$blackout, ['member' => 2, 'resource_id' => $third->id]])
        ->assertOpenApi('/booking-groups', 'post');
});

it('moves no member of a group into a blackout', function () {
    blackOut($this->chair);
    $group = $this->postJson('/api/booking-groups', ['members' => [
        hourFrom('2026-12-18T15:00:00Z', ['resource_id' => $this->stylist->id]),
        hourFrom('2026-12-18T15:00:00Z', ['resource_id' => $this->chair->id]),
    ]])->assertCreated();
    $path = '/api/booking-groups/'.$group->json('id');
    $move = ['members' => array_map(fn (int $id) => hourFrom('2026-12-18T21:00:00Z', ['booking_id' => $id]), $group->json('members.*.id'))];

    $this->patchJson($path, $move + ['reject_blackouts' => true], ['If-Match' => '"1"'])->assertConflict()
        ->assertJsonPath('code', 'blackout_conflict')
        ->assertJsonPath('conflicts', [['member' => 1, 'resource_id' => $this->chair->id, 'reason' => 'blackout']])
        ->assertOpenApi('/booking-groups/{group}', 'patch');
    $this->getJson($path)->assertExactJson($group->json());

    $this->patchJson($path, $move, ['If-Match' => '"1"'])->assertOk();
});

it('treats a blacked-out visit as a conflict in a series', function () {
    blackOut($this->stylist, '2027-01-12T00:00:00Z', '2027-01-13T00:00:00Z');
    $visit = fn (string $day) => ['members' => [hourFrom("{$day}T16:00:00Z", ['resource_id' => $this->stylist->id])]];
    $body = ['occurrences' => array_map($visit, ['2027-01-05', '2027-01-12', '2027-01-19']), 'reject_blackouts' => true];

    $this->postJson('/api/booking-series', ['mode' => 'all_or_nothing'] + $body)->assertConflict()
        ->assertJsonPath('code', 'blackout_conflict')->assertJsonPath('occurrences.0.occurrence', 1)
        ->assertJsonPath('occurrences.0.conflicts.0.reason', 'blackout')
        ->assertOpenApi('/booking-series', 'post');
    expect(Booking::count())->toBe(0)->and(DB::table('booking_series')->count())->toBe(0);

    $created = $this->postJson('/api/booking-series', $body, ['Idempotency-Key' => 'standing-1'])->assertCreated()
        ->assertOpenApi('/booking-series', 'post');
    expect($created->json('occurrences.*.result'))->toBe(['booked', 'conflict', 'booked']);
    $created->assertJsonPath('occurrences.1.conflicts.0.reason', 'blackout');
    expect(Booking::count())->toBe(2)->and(DB::table('booking_groups')->count())->toBe(2);
    $this->postJson('/api/booking-series', $body, ['Idempotency-Key' => 'standing-1'])->assertOk()->assertExactJson($created->json());
});

it('rejects a flag that is not a boolean', function (mixed $value) {
    $this->postJson($this->path, hourFrom('2026-12-18T21:00:00Z', ['reject_blackouts' => $value]))
        ->assertUnprocessable()->assertJsonValidationErrors('reject_blackouts');
})->with(['yes', null, 2]);
