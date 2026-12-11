<?php

use App\Models\Blackout;
use App\Models\Resource;
use App\Models\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->ana = Resource::factory()->create();
    $this->ben = Resource::factory()->create();
    $this->withHeaders(apiKeyHeader());
});

/** Mondays closed for both stylists, keyed per stylist and day like a nightly job would. */
function mondays(array $resources, array $days = ['2027-01-04', '2027-01-11', '2027-01-18']): array
{
    $items = [];
    foreach ($days as $day) {
        foreach ($resources as $resource) {
            $items[] = ['resource_id' => $resource->id, 'starts_at' => "{$day}T00:00:00-06:00", 'ends_at' => date('Y-m-d', strtotime("$day +1 day")).'T00:00:00-06:00',
                'note' => 'Closed Mondays', 'idempotency_key' => "closed-{$resource->id}-{$day}"];
        }
    }

    return $items;
}

it('creates every item across resources in request order', function () {
    $items = mondays([$this->ana, $this->ben]);
    $response = $this->postJson('/api/blackouts/bulk', ['items' => $items])->assertOk()
        ->assertJsonPath('created', 6)->assertJsonPath('replayed', 0)->assertJsonCount(6, 'blackouts')
        ->assertOpenApi('/blackouts/bulk', 'post');
    expect($response->json('blackouts.*.resource_id'))->toBe(array_column($items, 'resource_id'))
        ->and($response->json('blackouts.*.idempotency_key'))->toBe(array_column($items, 'idempotency_key'))
        ->and($response->json('blackouts.0.starts_at'))->toBe('2027-01-04T06:00:00+00:00')
        ->and($response->json('blackouts.0.ends_at'))->toBe('2027-01-05T06:00:00+00:00');

    $this->getJson("/api/resources/{$this->ben->id}/busy".listWindow('2027-01-01T00:00:00Z', '2027-02-01T00:00:00Z'))
        ->assertOk()->assertJsonCount(3);
});

it('replays existing keys so a job can resend its whole horizon', function () {
    $first = $this->postJson('/api/blackouts/bulk', ['items' => mondays([$this->ana])])->assertOk()->assertJsonPath('created', 3);
    $this->postJson('/api/blackouts/bulk', ['items' => mondays([$this->ana])])->assertOk()
        ->assertJsonPath('created', 0)->assertJsonPath('replayed', 3)->assertJsonPath('blackouts', $first->json('blackouts'));

    // The next run extends the horizon by a week: only the new day is created.
    $next = $this->postJson('/api/blackouts/bulk', ['items' => mondays([$this->ana], ['2027-01-11', '2027-01-18', '2027-01-25'])])
        ->assertOk()->assertJsonPath('created', 1)->assertJsonPath('replayed', 2);
    expect($next->json('blackouts.0.id'))->toBe($first->json('blackouts.1.id'));
    $this->assertDatabaseCount('blackouts', 4);
});

it('shares keys with single blackout creation on the same resource', function () {
    $item = mondays([$this->ana], ['2027-01-04'])[0];
    $single = $this->postJson("/api/resources/{$this->ana->id}/blackouts", array_diff_key($item, ['resource_id' => 1, 'idempotency_key' => 1]),
        ['Idempotency-Key' => $item['idempotency_key']])->assertCreated();
    $this->postJson('/api/blackouts/bulk', ['items' => [$item]])->assertOk()
        ->assertJsonPath('replayed', 1)->assertJsonPath('blackouts.0.id', $single->json('id'));
});

it('writes nothing when a key is reused with a different payload', function () {
    $this->postJson('/api/blackouts/bulk', ['items' => mondays([$this->ana])])->assertOk();
    $items = mondays([$this->ana, $this->ben], ['2027-01-11', '2027-01-25']);
    $items[0]['note'] = 'Training day';                      // existing key, new note
    $items[2]['starts_at'] = '2027-01-25T08:00:00-06:00';     // new key: fine
    $this->postJson('/api/blackouts/bulk', ['items' => $items])->assertUnprocessable()
        ->assertExactJson(['message' => 'Some idempotency keys were already used with a different blackout payload.', 'code' => 'idempotency_mismatch', 'items' => [0]])
        ->assertOpenApi('/blackouts/bulk', 'post');
    $this->assertDatabaseCount('blackouts', 3);
});

it('validates every item without writing anything', function (string $case, string $field) {
    $items = mondays([$this->ana], ['2027-01-04', '2027-01-11']);
    $payload = match ($case) {
        'missing' => [],
        'empty' => ['items' => []],
        'too many' => ['items' => array_fill(0, 501, $items[0])],
        'naive time' => ['items' => [$items[0], array_replace($items[1], ['ends_at' => '2027-01-12T00:00:00'])]],
        'reversed' => ['items' => [$items[0], array_replace($items[1], ['ends_at' => '2027-01-10T00:00:00Z'])]],
        'long note' => ['items' => [$items[0], array_replace($items[1], ['note' => str_repeat('a', 256)])]],
        'bad key' => ['items' => [$items[0], array_replace($items[1], ['idempotency_key' => 'has space'])]],
        'string resource' => ['items' => [$items[0], array_replace($items[1], ['resource_id' => 'ana'])]],
        'same key twice' => ['items' => [$items[0], array_replace($items[1], ['idempotency_key' => $items[0]['idempotency_key']])]],
    };
    $this->postJson('/api/blackouts/bulk', $payload)->assertUnprocessable()
        ->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors($field)
        ->assertOpenApi('/blackouts/bulk', 'post');
    $this->assertDatabaseCount('blackouts', 0);
})->with([
    ['missing', 'items'], ['empty', 'items'], ['too many', 'items'], ['naive time', 'items.1.ends_at'],
    ['reversed', 'items.1.ends_at'], ['long note', 'items.1.note'], ['bad key', 'items.1.idempotency_key'],
    ['string resource', 'items.1.resource_id'], ['same key twice', 'items.1.idempotency_key'],
]);

it('allows the same key on different resources and items without keys', function () {
    $items = mondays([$this->ana, $this->ben], ['2027-01-04']);
    $items[1]['idempotency_key'] = $items[0]['idempotency_key'];
    $items[] = array_replace($items[0], ['idempotency_key' => null]);
    $items[] = array_replace($items[0], ['idempotency_key' => null]);
    $this->postJson('/api/blackouts/bulk', ['items' => $items])->assertOk()->assertJsonPath('created', 4);
});

it('rejects unknown or foreign resources and deactivated ones without writing', function () {
    $foreign = Resource::factory()->create(['tenant_id' => Tenant::create(['name' => 'other'])->id]);
    $this->postJson('/api/blackouts/bulk', ['items' => mondays([$this->ana, $foreign])])->assertUnprocessable()
        ->assertJsonValidationErrors(['items.1.resource_id' => 'Unknown resource.']);

    $this->patchJson("/api/resources/{$this->ben->id}", ['active' => false])->assertOk();
    $this->postJson('/api/blackouts/bulk', ['items' => mondays([$this->ana, $this->ben])])->assertConflict()
        ->assertJsonPath('code', 'resource_inactive')->assertOpenApi('/blackouts/bulk', 'post');
    $this->assertDatabaseCount('blackouts', 0);
});

it('rolls every item back when one insert fails', function () {
    // Force a failure on the last row: a constraint the validator can't see.
    DB::statement("ALTER TABLE blackouts ADD CONSTRAINT test_no_xmas CHECK (lower(during) <> '2027-01-18T06:00:00Z'::timestamptz)");
    try {
        expect(fn () => $this->withoutExceptionHandling()->postJson('/api/blackouts/bulk', ['items' => mondays([$this->ana])]))
            ->toThrow(QueryException::class);
        expect(Blackout::count())->toBe(0);
    } finally {
        DB::statement('ALTER TABLE blackouts DROP CONSTRAINT test_no_xmas');
    }
});
