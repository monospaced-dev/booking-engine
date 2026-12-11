<?php

use App\Models\Resource;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->resource = Resource::factory()->create();
    $this->withHeaders(apiKeyHeader());
    $this->path = "/api/resources/{$this->resource->id}/bookings";
    $this->slot = ['starts_at' => '2026-12-18T16:00:00Z', 'ends_at' => '2026-12-18T17:00:00Z'];
});

function secondsBetween(string $from, string $to): int
{
    return (int) Carbon::parse($from)->diffInSeconds(Carbon::parse($to));
}

it('moves a held booking expiry later and bumps its version', function () {
    $hold = $this->postJson($this->path, $this->slot + ['hold_seconds' => 300])->assertCreated();
    $uri = $this->path.'/'.$hold->json('id');

    $extended = $this->postJson("$uri/extend", ['extend_seconds' => 600], ['If-Match' => '"1"'])
        ->assertOk()->assertHeader('ETag', '"2"')->assertJsonPath('status', 'held')->assertJsonPath('lock_version', 2)
        ->assertOpenApi('/resources/{resource}/bookings/{booking}/extend', 'post');
    expect(secondsBetween($hold->json('expires_at'), $extended->json('expires_at')))->toBe(600);
    // Original hold_seconds still drives idempotent replay of the POST.
    $this->getJson($uri)->assertJsonPath('expires_at', $extended->json('expires_at'));

    $this->postJson("$uri/confirm", [], ['If-Match' => '"2"'])->assertOk()->assertJsonPath('status', 'confirmed');
});

it('never lets a hold live longer than 30 minutes from creation', function () {
    $hold = $this->postJson($this->path, $this->slot + ['hold_seconds' => 900])->assertCreated();
    $uri = $this->path.'/'.$hold->json('id').'/extend';
    $full = $this->postJson($uri, ['extend_seconds' => 900], ['If-Match' => '"1"'])->assertOk();
    expect(secondsBetween($hold->json('expires_at'), $full->json('expires_at')))->toBe(900);

    $this->postJson($uri, ['extend_seconds' => 60], ['If-Match' => '"2"'])->assertUnprocessable()
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonValidationErrors(['extend_seconds' => 'A hold may not last more than 30 minutes in total.'])
        ->assertOpenApi('/resources/{resource}/bookings/{booking}/extend', 'post');
    $this->getJson($this->path.'/'.$hold->json('id'))->assertExactJson($full->json());
});

it('requires a matching If-Match and a valid extension', function (?string $tag, array $body, int $status, string $code) {
    $hold = $this->postJson($this->path, $this->slot + ['hold_seconds' => 300])->assertCreated();
    $headers = $tag === null ? [] : ['If-Match' => $tag];
    $this->postJson($this->path.'/'.$hold->json('id').'/extend', $body, $headers)
        ->assertStatus($status)->assertJsonPath('code', $code)
        ->assertOpenApi('/resources/{resource}/bookings/{booking}/extend', 'post');
    $this->getJson($this->path.'/'.$hold->json('id'))->assertExactJson($hold->json());
})->with([
    'missing If-Match' => [null, ['extend_seconds' => 60], 428, 'precondition_required'],
    'stale If-Match' => ['"2"', ['extend_seconds' => 60], 412, 'precondition_failed'],
    'weak If-Match' => ['W/"1"', ['extend_seconds' => 60], 412, 'precondition_failed'],
    'too short' => ['"1"', ['extend_seconds' => 59], 422, 'validation_failed'],
    'too long' => ['"1"', ['extend_seconds' => 901], 422, 'validation_failed'],
    'missing seconds' => ['"1"', [], 422, 'validation_failed'],
    'not an integer' => ['"1"', ['extend_seconds' => 'abc'], 422, 'validation_failed'],
]);

it('refuses bookings that are not live holds', function () {
    $confirmed = $this->postJson($this->path, $this->slot)->assertCreated();
    $this->postJson($this->path.'/'.$confirmed->json('id').'/extend', ['extend_seconds' => 60], ['If-Match' => '"1"'])
        ->assertConflict()->assertJsonPath('code', 'booking_not_held')
        ->assertOpenApi('/resources/{resource}/bookings/{booking}/extend', 'post');

    $cancelled = $this->postJson($this->path, ['starts_at' => '2026-12-19T16:00:00Z', 'ends_at' => '2026-12-19T17:00:00Z', 'hold_seconds' => 300])->assertCreated();
    $this->deleteJson($this->path.'/'.$cancelled->json('id'))->assertNoContent();
    $this->postJson($this->path.'/'.$cancelled->json('id').'/extend', ['extend_seconds' => 60], ['If-Match' => '"2"'])
        ->assertConflict()->assertJsonPath('code', 'booking_cancelled');

    $lapsed = $this->postJson($this->path, ['starts_at' => '2026-12-20T16:00:00Z', 'ends_at' => '2026-12-20T17:00:00Z', 'hold_seconds' => 60])->assertCreated();
    DB::update('UPDATE bookings SET expires_at = now() WHERE id = ?', [$lapsed->json('id')]);
    $this->postJson($this->path.'/'.$lapsed->json('id').'/extend', ['extend_seconds' => 60], ['If-Match' => '"1"'])
        ->assertStatus(410)->assertJsonPath('code', 'hold_expired')
        ->assertOpenApi('/resources/{resource}/bookings/{booking}/extend', 'post');

    // Once cleanup has removed it, the receipt still answers 410.
    $this->postJson($this->path, ['starts_at' => '2026-12-21T16:00:00Z', 'ends_at' => '2026-12-21T17:00:00Z'])->assertCreated();
    $this->assertDatabaseMissing('bookings', ['id' => $lapsed->json('id')]);
    $this->postJson($this->path.'/'.$lapsed->json('id').'/extend', ['extend_seconds' => 60], ['If-Match' => '"1"'])
        ->assertStatus(410)->assertJsonPath('code', 'hold_expired');
});

it('hides missing and foreign bookings', function () {
    $hold = $this->postJson($this->path, $this->slot + ['hold_seconds' => 300])->assertCreated();
    $other = Resource::factory()->create();
    $this->postJson("/api/resources/{$other->id}/bookings/".$hold->json('id').'/extend', ['extend_seconds' => 60], ['If-Match' => '"1"'])
        ->assertNotFound()->assertJsonPath('code', 'not_found');
    $this->postJson($this->path.'/999999/extend', ['extend_seconds' => 60], ['If-Match' => '"1"'])
        ->assertNotFound()->assertOpenApi('/resources/{resource}/bookings/{booking}/extend', 'post');
});

it('refuses to extend on a deactivated resource or through a group member', function () {
    $hold = $this->postJson($this->path, $this->slot + ['hold_seconds' => 300])->assertCreated();
    $group = $this->postJson('/api/booking-groups', ['hold_seconds' => 300, 'members' => [
        ['resource_id' => $this->resource->id, 'starts_at' => '2026-12-19T16:00:00Z', 'ends_at' => '2026-12-19T17:00:00Z'],
    ]])->assertCreated();
    $this->postJson($this->path.'/'.$group->json('members.0.id').'/extend', ['extend_seconds' => 60], ['If-Match' => '"1"'])
        ->assertConflict()->assertJsonPath('code', 'booking_in_group');

    $this->patchJson("/api/resources/{$this->resource->id}", ['active' => false])->assertOk();
    $this->postJson($this->path.'/'.$hold->json('id').'/extend', ['extend_seconds' => 60], ['If-Match' => '"1"'])
        ->assertConflict()->assertJsonPath('code', 'resource_inactive');
    $this->getJson($this->path.'/'.$hold->json('id'))->assertExactJson($hold->json());
});

it('extends every member of a held group together', function () {
    $chair = Resource::factory()->create();
    $group = $this->postJson('/api/booking-groups', ['hold_seconds' => 600, 'members' => [
        ['resource_id' => $this->resource->id] + $this->slot,
        ['resource_id' => $chair->id] + $this->slot,
    ]])->assertCreated();
    $uri = '/api/booking-groups/'.$group->json('id').'/extend';

    $this->postJson($uri, ['extend_seconds' => 60])->assertStatus(428);
    $this->postJson($uri, ['extend_seconds' => 60], ['If-Match' => '"2"'])->assertStatus(412);
    $extended = $this->postJson($uri, ['extend_seconds' => 900], ['If-Match' => '"1"'])->assertOk()
        ->assertHeader('ETag', '"2"')->assertJsonPath('status', 'held')
        ->assertOpenApi('/booking-groups/{group}/extend', 'post');
    expect(secondsBetween($group->json('expires_at'), $extended->json('expires_at')))->toBe(900)
        ->and($extended->json('members.*.expires_at'))->toBe([$extended->json('expires_at'), $extended->json('expires_at')])
        ->and($extended->json('members.*.lock_version'))->toBe([2, 2]);

    $this->postJson($uri, ['extend_seconds' => 600], ['If-Match' => '"2"'])->assertUnprocessable()
        ->assertJsonValidationErrors('extend_seconds')->assertOpenApi('/booking-groups/{group}/extend', 'post');
    $this->getJson('/api/booking-groups/'.$group->json('id'))->assertExactJson($extended->json());

    $this->postJson('/api/booking-groups/'.$group->json('id').'/confirm')->assertOk();
    $this->postJson($uri, ['extend_seconds' => 60], ['If-Match' => '"3"'])->assertConflict()->assertJsonPath('code', 'booking_not_held');
});

it('refuses to extend a cancelled or expired group', function () {
    $make = fn (string $day) => $this->postJson('/api/booking-groups', ['hold_seconds' => 60, 'members' => [
        ['resource_id' => $this->resource->id, 'starts_at' => "{$day}T16:00:00Z", 'ends_at' => "{$day}T17:00:00Z"],
    ]])->assertCreated()->json('id');
    $cancelled = $make('2026-12-18');
    $this->deleteJson("/api/booking-groups/{$cancelled}")->assertNoContent();
    $this->postJson("/api/booking-groups/{$cancelled}/extend", ['extend_seconds' => 60], ['If-Match' => '"2"'])
        ->assertConflict()->assertJsonPath('code', 'booking_cancelled');

    $expired = $make('2026-12-19');
    DB::update('UPDATE bookings SET expires_at = now() WHERE group_id = ?', [$expired]);
    $this->postJson("/api/booking-groups/{$expired}/extend", ['extend_seconds' => 60], ['If-Match' => '"1"'])
        ->assertStatus(410)->assertJsonPath('code', 'hold_expired')->assertOpenApi('/booking-groups/{group}/extend', 'post');
});
