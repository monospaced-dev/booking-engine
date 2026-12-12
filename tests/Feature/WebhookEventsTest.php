<?php

use App\Actions\ExpireBookingHolds;
use App\Models\Resource;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    fakeDns();
    $this->ana = Resource::factory()->create();
    $this->ben = Resource::factory()->create();
    $this->withHeaders(apiKeyHeader());
    $this->path = "/api/resources/{$this->ana->id}/bookings";
});

function deliveriesFor(int $endpointId): int
{
    return DB::table('webhook_deliveries')->where('endpoint_id', $endpointId)->count();
}

it('records an event for each step of a booking, in the same transaction', function () {
    $endpoint = registerWebhook();
    $hold = $this->postJson($this->path, ['starts_at' => '2026-12-18T16:00:00Z', 'ends_at' => '2026-12-18T17:00:00Z',
        'hold_seconds' => 300, 'metadata' => ['client' => 'Dana']])->assertCreated()->json();
    $uri = "{$this->path}/{$hold['id']}";
    $this->postJson("{$uri}/confirm")->assertOk();
    $this->patchJson($uri, ['starts_at' => '2026-12-18T18:00:00Z', 'ends_at' => '2026-12-18T19:00:00Z'], ['If-Match' => '"2"'])->assertOk();
    $this->deleteJson($uri)->assertNoContent();

    $events = webhookEvents();
    expect(array_column($events, 'type'))->toBe(['booking.created', 'booking.confirmed', 'booking.rescheduled', 'booking.cancelled'])
        ->and(array_column(array_column(array_column($events, 'data'), 'booking'), 'status'))->toBe(['held', 'confirmed', 'confirmed', 'cancelled'])
        ->and(array_column(array_column(array_column($events, 'data'), 'booking'), 'lock_version'))->toBe([1, 2, 3, 4])
        ->and(deliveriesFor($endpoint['id']))->toBe(4);

    expect($events[0]['data']['booking'])->toMatchArray([
        'id' => $hold['id'], 'resource_id' => $this->ana->id, 'external_type' => 'inspector',
        'external_id' => $this->ana->external_id, 'starts_at' => '2026-12-18T16:00:00+00:00',
        'ends_at' => '2026-12-18T17:00:00+00:00', 'cancelled_at' => null, 'group_id' => null,
    ])->and($events[0]['data']['booking']['expires_at'])->not->toBeNull()
        ->and($events[0]['data']['booking'])->not->toHaveKey('metadata')
        ->and($events[2]['data']['booking']['starts_at'])->toBe('2026-12-18T18:00:00+00:00')
        ->and($events[3]['data']['booking']['cancelled_at'])->not->toBeNull();
});

it('delivers each event only to webhooks subscribed to it', function () {
    $all = registerWebhook();
    $cancels = registerWebhook(['booking.cancelled'], 'https://hooks.example.com/cancels');
    $booking = $this->postJson($this->path, ['starts_at' => '2026-12-18T16:00:00Z', 'ends_at' => '2026-12-18T17:00:00Z'])->json();
    $this->deleteJson("{$this->path}/{$booking['id']}")->assertNoContent();

    expect(deliveriesFor($all['id']))->toBe(2)->and(deliveriesFor($cancels['id']))->toBe(1);
});

it('records nothing when no webhook listens, or the only one is switched off', function () {
    $this->postJson($this->path, ['starts_at' => '2026-12-18T16:00:00Z', 'ends_at' => '2026-12-18T17:00:00Z'])->assertCreated();
    $id = registerWebhook()['id'];
    $this->patchJson("/api/webhooks/{$id}", ['active' => false])->assertOk();
    $this->postJson($this->path, ['starts_at' => '2026-12-19T16:00:00Z', 'ends_at' => '2026-12-19T17:00:00Z'])->assertCreated();

    expect(webhookEvents())->toBe([]);
});

it("never sends one tenant's events to another tenant's webhook", function () {
    $otherTenant = Tenant::create(['name' => 'other']);
    registerWebhook(headers: apiKeyHeader($otherTenant->id));
    $this->postJson($this->path, ['starts_at' => '2026-12-18T16:00:00Z', 'ends_at' => '2026-12-18T17:00:00Z'])->assertCreated();

    expect(webhookEvents())->toBe([]);
});

it('records nothing for a rejected write, an idempotent replay or a repeated cancel', function () {
    registerWebhook();
    $payload = ['starts_at' => '2026-12-18T16:00:00Z', 'ends_at' => '2026-12-18T17:00:00Z'];
    $booking = $this->postJson($this->path, $payload, ['Idempotency-Key' => 'appt-1'])->assertCreated()->json();
    $this->postJson($this->path, $payload, ['Idempotency-Key' => 'appt-1'])->assertOk();
    $this->postJson($this->path, $payload)->assertConflict();
    $this->patchJson("{$this->path}/{$booking['id']}", $payload, ['If-Match' => '"9"'])->assertStatus(412);
    $this->deleteJson("{$this->path}/{$booking['id']}")->assertNoContent();
    $this->deleteJson("{$this->path}/{$booking['id']}")->assertNoContent();

    expect(array_column(webhookEvents(), 'type'))->toBe(['booking.created', 'booking.cancelled']);
});

it('announces a lapsed hold once, from the worker sweep, without anyone writing', function () {
    registerWebhook(['booking.hold_expired']);
    $hold = $this->postJson($this->path, ['starts_at' => '2026-12-18T16:00:00Z', 'ends_at' => '2026-12-18T17:00:00Z', 'hold_seconds' => 60])->json();
    DB::update('UPDATE bookings SET expires_at = now() WHERE id = ?', [$hold['id']]);

    expect(ExpireBookingHolds::sweep())->toBe(1)->and(ExpireBookingHolds::sweep())->toBe(0);
    $events = webhookEvents();
    expect($events)->toHaveCount(1)
        ->and($events[0]['type'])->toBe('booking.hold_expired')
        ->and($events[0]['data']['booking'])->toMatchArray(['id' => $hold['id'], 'status' => 'expired']);
    // The usual receipt is kept: confirming now still says the hold expired.
    $this->postJson("{$this->path}/{$hold['id']}/confirm")->assertStatus(410)->assertJsonPath('code', 'hold_expired');
});

it('announces a lapsed hold found by a later write on the same resource', function () {
    registerWebhook(['booking.hold_expired']);
    $hold = $this->postJson($this->path, ['starts_at' => '2026-12-18T16:00:00Z', 'ends_at' => '2026-12-18T17:00:00Z', 'hold_seconds' => 60])->json();
    DB::update('UPDATE bookings SET expires_at = now() WHERE id = ?', [$hold['id']]);
    $this->postJson($this->path, ['starts_at' => '2026-12-18T16:00:00Z', 'ends_at' => '2026-12-18T17:00:00Z'])->assertCreated();

    expect(array_column(webhookEvents(), 'type'))->toBe(['booking.hold_expired'])
        ->and(ExpireBookingHolds::sweep())->toBe(0);
});

it('records one event per step of a booking group, with every member', function () {
    registerWebhook();
    $members = [
        ['resource_id' => $this->ana->id, 'starts_at' => '2026-12-18T16:00:00Z', 'ends_at' => '2026-12-18T17:00:00Z'],
        ['resource_id' => $this->ben->id, 'starts_at' => '2026-12-18T17:00:00Z', 'ends_at' => '2026-12-18T17:30:00Z'],
    ];
    $group = $this->postJson('/api/booking-groups', ['members' => $members, 'hold_seconds' => 300])->assertCreated()->json();
    $this->postJson("/api/booking-groups/{$group['id']}/confirm")->assertOk();
    $this->patchJson("/api/booking-groups/{$group['id']}", ['members' => [
        ['booking_id' => $group['members'][0]['id'], 'starts_at' => '2026-12-18T18:00:00Z', 'ends_at' => '2026-12-18T19:00:00Z'],
        ['booking_id' => $group['members'][1]['id'], 'starts_at' => '2026-12-18T19:00:00Z', 'ends_at' => '2026-12-18T19:30:00Z'],
    ]], ['If-Match' => '"2"'])->assertOk();
    $this->deleteJson("/api/booking-groups/{$group['id']}")->assertNoContent();

    $events = webhookEvents();
    expect(array_column($events, 'type'))->toBe(['booking_group.created', 'booking_group.confirmed', 'booking_group.rescheduled', 'booking_group.cancelled'])
        ->and(array_column(array_column(array_column($events, 'data'), 'booking_group'), 'status'))->toBe(['held', 'confirmed', 'confirmed', 'cancelled'])
        ->and(array_column(array_column(array_column($events, 'data'), 'booking_group'), 'lock_version'))->toBe([1, 2, 3, 4]);
    expect(array_column($events[0]['data']['booking_group']['members'], 'resource_id'))->toBe([$this->ana->id, $this->ben->id])
        ->and($events[2]['data']['booking_group']['members'][1]['starts_at'])->toBe('2026-12-18T19:00:00+00:00')
        ->and($events[0]['data']['booking_group']['id'])->toBe($group['id']);
});

it('announces a lapsed group hold as one group event', function () {
    registerWebhook(['booking.hold_expired', 'booking_group.hold_expired']);
    $group = $this->postJson('/api/booking-groups', ['hold_seconds' => 300, 'members' => [
        ['resource_id' => $this->ana->id, 'starts_at' => '2026-12-18T16:00:00Z', 'ends_at' => '2026-12-18T17:00:00Z'],
        ['resource_id' => $this->ben->id, 'starts_at' => '2026-12-18T17:00:00Z', 'ends_at' => '2026-12-18T17:30:00Z'],
    ]])->assertCreated()->json();
    DB::update('UPDATE bookings SET expires_at = now() WHERE group_id = ?', [$group['id']]);

    ExpireBookingHolds::sweep();
    $events = webhookEvents();
    expect($events)->toHaveCount(1)
        ->and($events[0]['type'])->toBe('booking_group.hold_expired')
        ->and($events[0]['data']['booking_group']['status'])->toBe('expired')
        ->and(array_column($events[0]['data']['booking_group']['members'], 'status'))->toBe(['expired', 'expired']);
});
