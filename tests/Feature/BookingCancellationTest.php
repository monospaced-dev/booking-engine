<?php

use App\Models\Resource;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->resource = Resource::factory()->create();
    $this->withHeaders(apiKeyHeader());
    $this->path = "/api/resources/{$this->resource->id}/bookings";
    $this->times = ['starts_at' => '2026-09-01T09:00:00Z', 'ends_at' => '2026-09-01T10:00:00Z'];
    $this->created = $this->postJson($this->path, $this->times + ['metadata' => ['appointment_id' => 7]], ['Idempotency-Key' => 'appt-7'])->assertCreated();
    $this->uri = $this->path.'/'.$this->created->json('id');
});

it('keeps a cancelled booking readable with its cancellation time and a new version', function () {
    $this->deleteJson($this->uri)->assertNoContent();
    $response = $this->getJson($this->uri)->assertOk()->assertHeader('ETag', '"2"')
        ->assertJsonPath('status', 'cancelled')->assertJsonPath('lock_version', 2)->assertJsonPath('expires_at', null)
        ->assertJsonPath('starts_at', '2026-09-01T09:00:00+00:00')->assertJsonPath('metadata.appointment_id', 7)
        ->assertOpenApi('/resources/{resource}/bookings/{booking}', 'get');
    expect($response->json('cancelled_at'))->toMatch('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\+00:00$/');
    $this->created->assertJsonPath('status', 'confirmed')->assertJsonPath('cancelled_at', null);
});

it('stops blocking time once cancelled', function () {
    $this->postJson($this->path, $this->times)->assertConflict()->assertJsonPath('code', 'booking_conflict');
    $this->deleteJson($this->uri)->assertNoContent();
    $busy = "/api/resources/{$this->resource->id}/busy".listWindow('2026-09-01T00:00:00Z', '2026-09-02T00:00:00Z');
    $this->getJson($busy)->assertOk()->assertExactJson([]);
    $this->postJson('/api/busy', ['resource_ids' => [$this->resource->id], 'from' => '2026-09-01T00:00:00Z', 'to' => '2026-09-02T00:00:00Z'])
        ->assertOk()->assertExactJson(['busy' => [(string) $this->resource->id => []]]);
    $rebooked = $this->postJson($this->path, $this->times)->assertCreated();
    expect($rebooked->json('id'))->not->toBe($this->created->json('id'));
    $this->getJson($busy)->assertOk()->assertJsonCount(1);
});

it('lists cancelled bookings only when asked', function () {
    $this->deleteJson($this->uri)->assertNoContent();
    $live = $this->postJson($this->path, $this->times)->assertCreated();
    $this->getJson($this->path.listWindow())->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $live->json('id'));
    foreach (['true', '1'] as $flag) {
        $this->getJson($this->path.listWindow().'&include_cancelled='.$flag)->assertOk()
            ->assertJsonPath('*.id', [$this->created->json('id'), $live->json('id')])
            ->assertJsonPath('*.status', ['cancelled', 'confirmed'])
            ->assertOpenApi('/resources/{resource}/bookings', 'get');
    }
    $this->getJson($this->path.listWindow().'&include_cancelled=false')->assertOk()->assertJsonCount(1);
    $this->getJson($this->path.listWindow().'&include_cancelled=maybe')->assertUnprocessable()
        ->assertJsonValidationErrors('include_cancelled');
});

it('never lists expired holds even with include_cancelled', function () {
    $hold = $this->postJson($this->path, ['starts_at' => '2026-09-02T09:00:00Z', 'ends_at' => '2026-09-02T10:00:00Z', 'hold_seconds' => 60])->assertCreated();
    DB::update('UPDATE bookings SET expires_at = now() WHERE id = ?', [$hold->json('id')]);
    expect($this->getJson($this->path.listWindow().'&include_cancelled=true')->json('*.id'))->toBe([$this->created->json('id')]);
});

it('refuses to reschedule or confirm a cancelled booking and leaves it unchanged', function () {
    $this->deleteJson($this->uri)->assertNoContent();
    $before = $this->getJson($this->uri)->json();
    foreach (['"2"', '"1"'] as $tag) {
        $this->patchJson($this->uri, ['starts_at' => '2026-09-01T11:00:00Z', 'ends_at' => '2026-09-01T12:00:00Z'], ['If-Match' => $tag])
            ->assertConflict()->assertJsonPath('code', 'booking_cancelled')
            ->assertOpenApi('/resources/{resource}/bookings/{booking}', 'patch');
    }
    $this->postJson($this->uri.'/confirm')->assertConflict()->assertJsonPath('code', 'booking_cancelled');
    expect($this->getJson($this->uri)->json())->toBe($before);
});

it('replays the cancelled booking for a retry of the original POST', function () {
    $this->deleteJson($this->uri)->assertNoContent();
    $this->postJson($this->path, $this->times + ['metadata' => ['appointment_id' => 7]], ['Idempotency-Key' => 'appt-7'])
        ->assertOk()->assertJsonPath('id', $this->created->json('id'))->assertJsonPath('status', 'cancelled')
        ->assertHeader('ETag', '"2"')->assertOpenApi('/resources/{resource}/bookings', 'post');
    $this->postJson($this->path, ['starts_at' => '2026-09-01T11:00:00Z', 'ends_at' => '2026-09-01T12:00:00Z'], ['Idempotency-Key' => 'appt-7'])
        ->assertStatus(422)->assertJsonPath('code', 'idempotency_mismatch');
    $this->assertDatabaseCount('bookings', 1);
});

it('cancels a live hold so it stops blocking before expiry', function () {
    $slot = ['starts_at' => '2026-09-03T09:00:00Z', 'ends_at' => '2026-09-03T10:00:00Z'];
    $hold = $this->postJson($this->path, $slot + ['hold_seconds' => 900])->assertCreated();
    $this->deleteJson($this->path.'/'.$hold->json('id'))->assertNoContent();
    $this->getJson($this->path.'/'.$hold->json('id'))->assertJsonPath('status', 'cancelled')->assertJsonPath('expires_at', null);
    $this->postJson($this->path, $slot)->assertCreated();
});

it('enforces the cancelled state invariants in Postgres', function (string $assignment) {
    try {
        DB::transaction(fn () => DB::update('UPDATE bookings SET '.$assignment.' WHERE id = ?', [$this->created->json('id')]));
        $this->fail('PostgreSQL must reject an invalid cancelled state.');
    } catch (QueryException $e) {
        expect($e->getCode())->toBe('23514');
    }
})->with([
    "status = 'cancelled'",
    'cancelled_at = now()',
    "status = 'cancelled', cancelled_at = now(), expires_at = now()",
]);
