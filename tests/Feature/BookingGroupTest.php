<?php

use App\Models\Booking;
use App\Models\Resource;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

const GROUP_CONFLICT = 'Requested time overlaps an existing booking for one or more members.';

beforeEach(function () {
    $this->stylist = Resource::factory()->create();
    $this->chair = Resource::factory()->create();
    $this->withHeaders(apiKeyHeader());
});

/** A 10:00-11:00 Chicago member on each resource, the first carrying metadata. */
function groupMembers(Resource $first, Resource $second): array
{
    return [
        ['resource_id' => $first->id, 'starts_at' => '2026-12-18T10:00:00-06:00', 'ends_at' => '2026-12-18T11:00:00-06:00', 'metadata' => ['appointment_id' => 1001]],
        ['resource_id' => $second->id, 'starts_at' => '2026-12-18T10:00:00-06:00', 'ends_at' => '2026-12-18T11:00:00-06:00'],
    ];
}

it('creates every member in one call and returns them in request order', function () {
    // The chair has the higher id, so request order differs from insertion order.
    $created = $this->postJson('/api/booking-groups', ['members' => groupMembers($this->chair, $this->stylist)])
        ->assertCreated()->assertHeader('ETag', '"1"')
        ->assertJsonPath('status', 'confirmed')->assertJsonPath('lock_version', 1)->assertJsonPath('expires_at', null)
        ->assertJsonPath('members.0.resource_id', $this->chair->id)->assertJsonPath('members.1.resource_id', $this->stylist->id)
        ->assertJsonPath('members.0.metadata.appointment_id', 1001)
        ->assertJsonPath('members.0.starts_at', '2026-12-18T16:00:00+00:00')
        ->assertOpenApi('/booking-groups', 'post');
    $id = $created->json('id');
    expect($created->json('members.*.group_id'))->toBe([$id, $id]);
    expect($created->json('members.0'))->not->toHaveKey('group_position');

    $this->getJson("/api/booking-groups/{$id}")->assertOk()->assertHeader('ETag', '"1"')
        ->assertExactJson($created->json())->assertOpenApi('/booking-groups/{group}', 'get');
    $this->getJson("/api/resources/{$this->stylist->id}/bookings/".$created->json('members.1.id'))
        ->assertOk()->assertJsonPath('group_id', $id);
    $this->postJson('/api/busy', ['resource_ids' => [$this->stylist->id, $this->chair->id], 'from' => '2026-12-18T00:00:00Z', 'to' => '2026-12-19T00:00:00Z'])
        ->assertOk()->assertJsonCount(1, 'busy.'.$this->stylist->id)->assertJsonCount(1, 'busy.'.$this->chair->id);
});

it('creates nothing when any member conflicts and names every conflicting member', function () {
    $third = Resource::factory()->create();
    $this->postJson("/api/resources/{$this->chair->id}/bookings", ['starts_at' => '2026-12-18T16:30:00Z', 'ends_at' => '2026-12-18T17:30:00Z'])->assertCreated();
    $this->postJson("/api/resources/{$third->id}/bookings", ['starts_at' => '2026-12-18T16:00:00Z', 'ends_at' => '2026-12-18T17:00:00Z'])->assertCreated();
    $members = groupMembers($this->stylist, $this->chair);
    $members[] = ['resource_id' => $third->id, 'starts_at' => '2026-12-18T10:00:00-06:00', 'ends_at' => '2026-12-18T11:00:00-06:00'];

    $this->postJson('/api/booking-groups', ['members' => $members])->assertConflict()
        ->assertExactJson(['message' => GROUP_CONFLICT, 'error' => GROUP_CONFLICT, 'code' => 'booking_conflict', 'conflicts' => [
            ['member' => 1, 'resource_id' => $this->chair->id],
            ['member' => 2, 'resource_id' => $third->id],
        ]])->assertOpenApi('/booking-groups', 'post');
    expect(Booking::whereNotNull('group_id')->count())->toBe(0);
    $this->assertDatabaseCount('booking_groups', 0);
    $this->assertDatabaseCount('bookings', 2);
});

it('validates members without writing anything', function (string $case, string $field) {
    $members = groupMembers($this->stylist, $this->chair);
    $payload = match ($case) {
        'missing' => [],
        'empty' => ['members' => []],
        'too many' => ['members' => array_map(fn ($i) => ['resource_id' => $this->stylist->id,
            'starts_at' => sprintf('2026-12-18T%02d:00:00Z', $i), 'ends_at' => sprintf('2026-12-18T%02d:30:00Z', $i)], range(0, 10))],
        'not a list' => ['members' => ['a' => $members[0]]],
        'string resource' => ['members' => [array_replace($members[0], ['resource_id' => 'abc'])]],
        'naive start' => ['members' => [array_replace($members[0], ['starts_at' => '2026-12-18T10:00:00'])]],
        'end before start' => ['members' => [array_replace($members[0], ['ends_at' => '2026-12-18T09:00:00-06:00'])]],
        'nested metadata' => ['members' => [array_replace($members[0], ['metadata' => ['a' => ['b' => 1]]])]],
        'short hold' => ['members' => $members, 'hold_seconds' => 30],
    };
    $this->postJson('/api/booking-groups', $payload)->assertUnprocessable()
        ->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors($field)
        ->assertOpenApi('/booking-groups', 'post');
    $this->assertDatabaseCount('booking_groups', 0);
    $this->assertDatabaseCount('bookings', 0);
})->with([
    ['missing', 'members'], ['empty', 'members'], ['too many', 'members'], ['not a list', 'members'],
    ['string resource', 'members.0.resource_id'], ['naive start', 'members.0.starts_at'],
    ['end before start', 'members.0.ends_at'], ['nested metadata', 'members.0.metadata'], ['short hold', 'hold_seconds'],
]);

it('rejects resources from another tenant as unknown', function () {
    $foreign = Resource::factory()->create(['tenant_id' => Tenant::create(['name' => 'other'])->id]);
    $this->postJson('/api/booking-groups', ['members' => groupMembers($this->stylist, $foreign)])
        ->assertUnprocessable()->assertJsonValidationErrors(['members.1.resource_id' => 'Unknown resource.']);
    $this->assertDatabaseCount('bookings', 0);
});

it('rejects members overlapping each other on one resource but allows back-to-back ones', function () {
    $colour = ['resource_id' => $this->stylist->id, 'starts_at' => '2026-12-18T10:00:00Z', 'ends_at' => '2026-12-18T11:00:00Z'];
    $this->postJson('/api/booking-groups', ['members' => [$colour, array_replace($colour, ['starts_at' => '2026-12-18T10:30:00Z', 'ends_at' => '2026-12-18T11:30:00Z'])]])
        ->assertUnprocessable()->assertJsonValidationErrors(['members.1.starts_at' => 'Overlaps member 0 on the same resource.']);
    $this->postJson('/api/booking-groups', ['members' => [$colour, array_replace($colour, ['starts_at' => '2026-12-18T11:00:00Z', 'ends_at' => '2026-12-18T11:45:00Z'])]])
        ->assertCreated()->assertJsonCount(2, 'members');
});

it('replays a matching retry and rejects a changed payload for the same key', function () {
    $payload = ['members' => groupMembers($this->stylist, $this->chair), 'hold_seconds' => 600];
    $created = $this->postJson('/api/booking-groups', $payload, ['Idempotency-Key' => 'checkout-77'])->assertCreated()
        ->assertJsonPath('idempotency_key', 'checkout-77');
    $this->postJson('/api/booking-groups', $payload, ['Idempotency-Key' => 'checkout-77'])->assertOk()
        ->assertExactJson($created->json())->assertOpenApi('/booking-groups', 'post');

    $changed = $payload;
    $changed['members'][1]['starts_at'] = '2026-12-18T10:15:00-06:00';
    foreach ([$changed, ['members' => $payload['members']], ['members' => array_reverse($payload['members']), 'hold_seconds' => 600]] as $different) {
        $this->postJson('/api/booking-groups', $different, ['Idempotency-Key' => 'checkout-77'])
            ->assertStatus(422)->assertJsonPath('code', 'idempotency_mismatch');
    }
    $this->assertDatabaseCount('booking_groups', 1);

    $this->deleteJson('/api/booking-groups/'.$created->json('id'))->assertNoContent();
    $this->postJson('/api/booking-groups', $payload, ['Idempotency-Key' => 'checkout-77'])->assertOk()
        ->assertJsonPath('id', $created->json('id'))->assertJsonPath('status', 'cancelled');
});

it('holds every member until the group is confirmed', function () {
    $held = $this->postJson('/api/booking-groups', ['members' => groupMembers($this->stylist, $this->chair), 'hold_seconds' => 600])
        ->assertCreated()->assertJsonPath('status', 'held')->assertJsonPath('hold_seconds', 600);
    expect($held->json('expires_at'))->not->toBeNull()
        ->and($held->json('members.*.status'))->toBe(['held', 'held'])
        ->and($held->json('members.*.expires_at'))->toBe([$held->json('expires_at'), $held->json('expires_at')]);
    $uri = '/api/booking-groups/'.$held->json('id').'/confirm';

    $this->postJson($uri, [], ['If-Match' => '"2"'])->assertStatus(412)->assertJsonPath('code', 'precondition_failed');
    $confirmed = $this->postJson($uri, [], ['If-Match' => '"1"'])->assertOk()->assertHeader('ETag', '"2"')
        ->assertJsonPath('status', 'confirmed')->assertJsonPath('expires_at', null)->assertJsonPath('lock_version', 2)
        ->assertOpenApi('/booking-groups/{group}/confirm', 'post');
    expect($confirmed->json('members.*.status'))->toBe(['confirmed', 'confirmed'])
        ->and($confirmed->json('members.*.lock_version'))->toBe([2, 2]);
    $this->postJson($uri)->assertOk()->assertExactJson($confirmed->json());
});

it('expires a held group as a whole and frees its key', function () {
    $payload = ['members' => groupMembers($this->stylist, $this->chair), 'hold_seconds' => 60];
    $held = $this->postJson('/api/booking-groups', $payload, ['Idempotency-Key' => 'late'])->assertCreated();
    $id = $held->json('id');
    DB::update('UPDATE bookings SET expires_at = now() WHERE group_id = ?', [$id]);

    $this->getJson("/api/booking-groups/{$id}")->assertOk()->assertJsonPath('status', 'expired');
    $this->postJson("/api/booking-groups/{$id}/confirm")->assertStatus(410)->assertJsonPath('code', 'hold_expired')
        ->assertOpenApi('/booking-groups/{group}/confirm', 'post');

    // Cleanup on the chair also removes the stylist member, so the group never half-expires.
    $this->postJson("/api/resources/{$this->chair->id}/bookings", ['starts_at' => '2026-12-19T16:00:00Z', 'ends_at' => '2026-12-19T17:00:00Z'])->assertCreated();
    expect(Booking::where('group_id', $id)->count())->toBe(0);
    $this->getJson("/api/booking-groups/{$id}")->assertOk()->assertJsonPath('status', 'expired')->assertJsonCount(0, 'members')
        ->assertOpenApi('/booking-groups/{group}', 'get');

    $again = $this->postJson('/api/booking-groups', $payload, ['Idempotency-Key' => 'late'])->assertCreated();
    expect($again->json('id'))->not->toBe($id);
});

it('cancels every member at once and frees their slots', function () {
    $group = $this->postJson('/api/booking-groups', ['members' => groupMembers($this->stylist, $this->chair)])->assertCreated();
    $uri = '/api/booking-groups/'.$group->json('id');

    $this->deleteJson($uri, [], ['If-Match' => '"9"'])->assertStatus(412);
    expect(Booking::where('group_id', $group->json('id'))->pluck('status')->all())->toBe(['confirmed', 'confirmed']);

    $this->deleteJson($uri, [], ['If-Match' => '"1"'])->assertNoContent()->assertOpenApi('/booking-groups/{group}', 'delete');
    $cancelled = $this->getJson($uri)->assertOk()->assertJsonPath('status', 'cancelled')->assertJsonPath('lock_version', 2);
    expect($cancelled->json('cancelled_at'))->not->toBeNull()
        ->and($cancelled->json('members.*.status'))->toBe(['cancelled', 'cancelled']);
    $this->postJson('/api/busy', ['resource_ids' => [$this->stylist->id, $this->chair->id], 'from' => '2026-12-18T00:00:00Z', 'to' => '2026-12-19T00:00:00Z'])
        ->assertOk()->assertExactJson(['busy' => [(string) $this->stylist->id => [], (string) $this->chair->id => []]]);
    $this->deleteJson($uri)->assertNoContent();
    $this->postJson($uri.'/confirm')->assertConflict()->assertJsonPath('code', 'booking_cancelled');
});

it('reschedules every member atomically, even into a sibling\'s old time', function () {
    $colour = ['resource_id' => $this->stylist->id, 'starts_at' => '2026-12-18T10:00:00Z', 'ends_at' => '2026-12-18T11:00:00Z'];
    $blowout = ['resource_id' => $this->stylist->id, 'starts_at' => '2026-12-18T11:00:00Z', 'ends_at' => '2026-12-18T11:45:00Z'];
    $held = $this->postJson('/api/booking-groups', ['members' => [$colour, $blowout], 'hold_seconds' => 900])->assertCreated();
    $uri = '/api/booking-groups/'.$held->json('id');
    $ids = $held->json('members.*.id');

    $moved = $this->patchJson($uri, ['members' => [
        ['booking_id' => $ids[0], 'starts_at' => '2026-12-18T10:30:00Z', 'ends_at' => '2026-12-18T11:30:00Z'],
        ['booking_id' => $ids[1], 'starts_at' => '2026-12-18T11:30:00Z', 'ends_at' => '2026-12-18T12:15:00Z'],
    ]], ['If-Match' => '"1"'])->assertOk()->assertHeader('ETag', '"2"')
        ->assertJsonPath('status', 'held')->assertJsonPath('expires_at', $held->json('expires_at'))
        ->assertJsonPath('members.0.starts_at', '2026-12-18T10:30:00+00:00')->assertJsonPath('members.1.ends_at', '2026-12-18T12:15:00+00:00')
        ->assertOpenApi('/booking-groups/{group}', 'patch');
    expect($moved->json('members.*.lock_version'))->toBe([2, 2])
        ->and($moved->json('members.*.cancelled_at'))->toBe([null, null]);
});

it('leaves the group unchanged when a reschedule hits another booking', function () {
    $group = $this->postJson('/api/booking-groups', ['members' => groupMembers($this->stylist, $this->chair)])->assertCreated();
    $uri = '/api/booking-groups/'.$group->json('id');
    $this->postJson("/api/resources/{$this->chair->id}/bookings", ['starts_at' => '2026-12-18T18:00:00Z', 'ends_at' => '2026-12-18T19:00:00Z'])->assertCreated();
    $ids = $group->json('members.*.id');

    $this->patchJson($uri, ['members' => [
        ['booking_id' => $ids[0], 'starts_at' => '2026-12-18T18:00:00Z', 'ends_at' => '2026-12-18T19:00:00Z'],
        ['booking_id' => $ids[1], 'starts_at' => '2026-12-18T18:00:00Z', 'ends_at' => '2026-12-18T19:00:00Z'],
    ]], ['If-Match' => '"1"'])->assertConflict()
        ->assertJsonPath('code', 'booking_conflict')->assertJsonPath('conflicts', [['member' => 1, 'resource_id' => $this->chair->id]])
        ->assertOpenApi('/booking-groups/{group}', 'patch');
    $this->getJson($uri)->assertExactJson($group->json());
});

it('guards group reschedules with If-Match and a complete member list', function () {
    $group = $this->postJson('/api/booking-groups', ['members' => groupMembers($this->stylist, $this->chair)])->assertCreated();
    $uri = '/api/booking-groups/'.$group->json('id');
    [$a, $b] = $group->json('members.*.id');
    $other = $this->postJson("/api/resources/{$this->chair->id}/bookings", ['starts_at' => '2026-12-20T16:00:00Z', 'ends_at' => '2026-12-20T17:00:00Z'])->json('id');
    $move = fn ($id) => ['booking_id' => $id, 'starts_at' => '2026-12-18T18:00:00Z', 'ends_at' => '2026-12-18T19:00:00Z'];

    $this->patchJson($uri, ['members' => [$move($a), $move($b)]])->assertStatus(428)->assertJsonPath('code', 'precondition_required')
        ->assertOpenApi('/booking-groups/{group}', 'patch');
    $this->patchJson($uri, ['members' => [$move($a), $move($b)]], ['If-Match' => '"2"'])->assertStatus(412)
        ->assertOpenApi('/booking-groups/{group}', 'patch');
    foreach ([[$move($a)], [$move($a), $move($a)], [$move($a), $move($other)], [$move($a), $move($b), $move($other)]] as $members) {
        $this->patchJson($uri, ['members' => $members], ['If-Match' => '"1"'])->assertUnprocessable()->assertJsonValidationErrors('members');
    }
    $this->getJson($uri)->assertExactJson($group->json());

    $this->deleteJson($uri)->assertNoContent();
    $this->patchJson($uri, ['members' => [$move($a), $move($b)]], ['If-Match' => '"1"'])->assertConflict()
        ->assertJsonPath('code', 'booking_cancelled');
});

it('only lets members change through their group', function () {
    $group = $this->postJson('/api/booking-groups', ['members' => groupMembers($this->stylist, $this->chair), 'hold_seconds' => 600])->assertCreated();
    $member = "/api/resources/{$this->stylist->id}/bookings/".$group->json('members.0.id');
    $before = $this->getJson($member)->assertOk()->json();

    $this->patchJson($member, ['starts_at' => '2026-12-18T18:00:00Z', 'ends_at' => '2026-12-18T19:00:00Z'], ['If-Match' => '"1"'])
        ->assertConflict()->assertJsonPath('code', 'booking_in_group')->assertOpenApi('/resources/{resource}/bookings/{booking}', 'patch');
    $this->deleteJson($member)->assertConflict()->assertJsonPath('code', 'booking_in_group')
        ->assertOpenApi('/resources/{resource}/bookings/{booking}', 'delete');
    $this->postJson($member.'/confirm')->assertConflict()->assertJsonPath('code', 'booking_in_group')
        ->assertOpenApi('/resources/{resource}/bookings/{booking}/confirm', 'post');
    expect($this->getJson($member)->json())->toBe($before);
});

it('refuses new busy time on a deactivated resource but still cancels', function () {
    $held = $this->postJson('/api/booking-groups', ['members' => groupMembers($this->stylist, $this->chair), 'hold_seconds' => 600])->assertCreated();
    $this->patchJson("/api/resources/{$this->chair->id}", ['active' => false])->assertOk();

    $this->postJson('/api/booking-groups', ['members' => [['resource_id' => $this->chair->id, 'starts_at' => '2026-12-21T10:00:00Z', 'ends_at' => '2026-12-21T11:00:00Z']]])
        ->assertConflict()->assertJsonPath('code', 'resource_inactive')->assertOpenApi('/booking-groups', 'post');
    $this->postJson('/api/booking-groups/'.$held->json('id').'/confirm')->assertConflict()->assertJsonPath('code', 'resource_inactive');
    $this->getJson('/api/booking-groups/'.$held->json('id'))->assertJsonPath('status', 'held');
    $this->deleteJson('/api/booking-groups/'.$held->json('id'))->assertNoContent();
    $this->assertDatabaseCount('booking_groups', 1);
});

it('keeps groups tenant scoped', function () {
    $group = $this->postJson('/api/booking-groups', ['members' => groupMembers($this->stylist, $this->chair)])->assertCreated();
    $uri = '/api/booking-groups/'.$group->json('id');
    $foreign = apiKeyHeader(Tenant::create(['name' => 'other'])->id) + ['If-Match' => '"1"'];
    $this->getJson($uri, $foreign)->assertNotFound()->assertExactJson(['message' => 'Resource not found.', 'code' => 'not_found']);
    $this->patchJson($uri, ['members' => []], $foreign)->assertNotFound();
    $this->deleteJson($uri, [], $foreign)->assertNotFound();
    $this->postJson($uri.'/confirm', [], $foreign)->assertNotFound();
    $this->getJson($uri)->assertExactJson($group->json());
    $this->getJson('/api/booking-groups/0')->assertNotFound()->assertJsonPath('code', 'route_not_found');
});
