<?php

use App\Actions\CreateBooking;
use App\Models\Resource;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

function versionedBooking(Resource $resource)
{
    return (new CreateBooking)->handle($resource->id, $resource->external_type, $resource->external_id,
        Carbon::parse('2026-07-21T09:00:00Z'), Carbon::parse('2026-07-21T10:00:00Z'));
}

it('conditionally cancels using one parent-scoped version comparison statement', function () {
    $resource = Resource::factory()->create();
    $booking = versionedBooking($resource);
    $queries = [];
    DB::listen(function ($event) use (&$queries) {
        if (str_starts_with($event->sql, "UPDATE bookings SET status = 'cancelled'")) {
            $queries[] = $event->sql;
        }
    });
    $this->withHeaders(apiKeyHeader())->deleteJson("/api/resources/{$resource->id}/bookings/{$booking->id}", [], ['If-Match' => '"1"'])
        ->assertNoContent()->assertOpenApi('/resources/{resource}/bookings/{booking}', 'delete');
    expect($queries)->toHaveCount(1);
    expect($queries[0])->toContain('resource_id = ?', 'lock_version = ?');
    $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'status' => 'cancelled', 'lock_version' => 2, 'expires_at' => null]);
});

it('leaves a booking unchanged for stale or malformed optional If-Match', function (string $tag) {
    $resource = Resource::factory()->create();
    $booking = versionedBooking($resource);
    $this->withHeaders(apiKeyHeader())->deleteJson("/api/resources/{$resource->id}/bookings/{$booking->id}", [], ['If-Match' => $tag])
        ->assertStatus(412)->assertJsonPath('code', 'precondition_failed')
        ->assertOpenApi('/resources/{resource}/bookings/{booking}', 'delete');
    $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'lock_version' => 1, 'status' => 'confirmed', 'cancelled_at' => null]);
})->with(['"2"', '1', 'W/"1"', '*', '"1", "2"', '"0"', '"2147483648"', '', '"1"'."\n"]);

it('cancels unconditionally without If-Match and hides ownership mismatches', function () {
    $resource = Resource::factory()->create();
    $other = Resource::factory()->create();
    $booking = versionedBooking($resource);
    $this->withHeaders(apiKeyHeader())->deleteJson("/api/resources/{$other->id}/bookings/{$booking->id}", [], ['If-Match' => '"2"'])->assertNotFound();
    $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'status' => 'confirmed']);
    $this->deleteJson("/api/resources/{$resource->id}/bookings/{$booking->id}")->assertNoContent();
    $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'status' => 'cancelled']);
});

it('treats cancelling an already-cancelled booking as a no-op, even with a stale version', function (?string $tag) {
    $resource = Resource::factory()->create();
    $booking = versionedBooking($resource);
    $this->withHeaders(apiKeyHeader());
    $uri = "/api/resources/{$resource->id}/bookings/{$booking->id}";
    $this->deleteJson($uri)->assertNoContent();
    $before = DB::table('bookings')->where('id', $booking->id)->first();
    $this->deleteJson($uri, [], $tag === null ? [] : ['If-Match' => $tag])->assertNoContent()
        ->assertOpenApi('/resources/{resource}/bookings/{booking}', 'delete');
    expect(DB::table('bookings')->where('id', $booking->id)->first())->toEqual($before);
})->with([null, '"1"', '"2"']);
