<?php

namespace App\Http\Controllers;

use App\Helpers\BookingRange;
use App\Models\Blackout;
use App\Models\Resource;
use App\Rules\BookingDuration;
use App\Rules\ExplicitDatetimeOffset;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BlackoutBulkController extends Controller
{
    public const MAX_ITEMS = 500;

    /**
     * Create many blackouts, possibly across resources, in one transaction: all
     * are written or none are. Recurrence stays in the caller, which expands
     * "closed every Monday" into concrete ranges. Items with an idempotency_key
     * that already exists on their resource with the same payload are returned
     * as replayed instead of duplicated, so a scheduled job can resend safely.
     */
    public function __invoke(Request $request): JsonResponse
    {
        $items = $this->validatedItems($request);
        $tenantId = $request->attributes->get('tenant_id');

        $resourceIds = array_values(array_unique(array_column($items, 'resource_id')));
        $owned = Resource::forTenant($tenantId)->whereIn('id', $resourceIds)->pluck('id')->all();
        $unknown = [];
        foreach ($items as $item) {
            if (! in_array($item['resource_id'], $owned, true)) {
                $unknown["items.{$item['index']}.resource_id"] = 'Unknown resource.';
            }
        }
        if ($unknown !== []) {
            throw ValidationException::withMessages($unknown);
        }

        $seen = [];
        foreach ($items as $item) {
            if ($item['idempotency_key'] !== null) {
                $pair = $item['resource_id'].'|'.$item['idempotency_key'];
                if (isset($seen[$pair])) {
                    throw ValidationException::withMessages([
                        "items.{$item['index']}.idempotency_key" => "Duplicates the key of item {$seen[$pair]} on the same resource.",
                    ]);
                }
                $seen[$pair] = $item['index'];
            }
        }

        // A concurrent request can commit the same keys between our read and
        // insert (23505). Run once more: the second pass sees them as replays.
        try {
            return $this->write($items, $resourceIds);
        } catch (QueryException $e) {
            if ($e->getCode() !== '23505') {
                throw $e;
            }

            return $this->write($items, $resourceIds);
        }
    }

    private function write(array $items, array $resourceIds): JsonResponse
    {
        return DB::transaction(function () use ($items, $resourceIds) {
            sort($resourceIds);
            foreach ($resourceIds as $resourceId) {
                Resource::lockActiveForWrite($resourceId);
            }

            $existing = $this->existingByKey($items);
            $mismatched = [];
            foreach ($items as $item) {
                $stored = $existing[$item['resource_id'].'|'.$item['idempotency_key']] ?? null;
                if ($stored !== null && ! $this->matches($stored, $item)) {
                    $mismatched[] = $item['index'];
                }
            }
            if ($mismatched !== []) {
                throw new HttpResponseException(response()->json([
                    'message' => 'Some idempotency keys were already used with a different blackout payload.',
                    'code' => 'idempotency_mismatch',
                    'items' => $mismatched,
                ], 422));
            }

            $results = [];
            $created = 0;
            foreach ($items as $item) {
                $stored = $existing[$item['resource_id'].'|'.$item['idempotency_key']] ?? null;
                if ($stored === null) {
                    $stored = Blackout::create([
                        'resource_id' => $item['resource_id'],
                        'during' => BookingRange::literal($item['starts_at'], $item['ends_at']),
                        'note' => $item['note'],
                        'idempotency_key' => $item['idempotency_key'],
                    ])->refresh();
                    $created++;
                }
                $results[] = $stored;
            }

            return response()->json([
                'created' => $created,
                'replayed' => count($items) - $created,
                'blackouts' => $results,
            ]);
        });
    }

    /** @return array<string, Blackout> keyed by "resource_id|key", locked for this transaction */
    private function existingByKey(array $items): array
    {
        $keyed = array_filter($items, fn ($item) => $item['idempotency_key'] !== null);
        if ($keyed === []) {
            return [];
        }
        $query = Blackout::query()->lockForUpdate()->where(function ($q) use ($keyed) {
            foreach ($keyed as $item) {
                $q->orWhere(fn ($pair) => $pair->where('resource_id', $item['resource_id'])
                    ->where('idempotency_key', $item['idempotency_key']));
            }
        });

        return $query->get()->keyBy(fn (Blackout $b) => $b->resource_id.'|'.$b->idempotency_key)->all();
    }

    private function matches(Blackout $stored, array $item): bool
    {
        $range = $stored->parseDuring($stored->during);

        return $range['starts_at']->equalTo($item['starts_at']) && $range['ends_at']->equalTo($item['ends_at'])
            && $stored->note === $item['note'];
    }

    /** @return list<array<string, mixed>> normalised items in request order */
    private function validatedItems(Request $request): array
    {
        $input = $request->input('items');
        $rules = ['items' => ['required', 'array', 'list', 'min:1', 'max:'.self::MAX_ITEMS]];
        foreach (array_slice(is_array($input) ? $input : [], 0, self::MAX_ITEMS, true) as $i => $item) {
            $rules["items.$i"] = ['required', 'array'];
            $rules["items.$i.resource_id"] = ['required', function ($attribute, $value, $fail) {
                if (! is_int($value) || $value < 1) {
                    $fail('The :attribute must be a positive integer.');
                }
            }];
            $rules["items.$i.starts_at"] = ['required', 'date', new ExplicitDatetimeOffset];
            $rules["items.$i.ends_at"] = ['required', 'date', new ExplicitDatetimeOffset, "after:items.$i.starts_at",
                new BookingDuration(is_array($item) ? ($item['starts_at'] ?? null) : null)];
            $rules["items.$i.note"] = ['nullable', 'string', 'max:255'];
            $rules["items.$i.idempotency_key"] = ['nullable', 'string', 'regex:/^[A-Za-z0-9_-]{1,128}$/D'];
        }
        $validated = $request->validate($rules);

        return array_map(fn (int $i) => [
            'index' => $i,
            'resource_id' => $validated['items'][$i]['resource_id'],
            'starts_at' => Carbon::parse($validated['items'][$i]['starts_at'])->utc()->startOfSecond(),
            'ends_at' => Carbon::parse($validated['items'][$i]['ends_at'])->utc()->startOfSecond(),
            'note' => $validated['items'][$i]['note'] ?? null,
            'idempotency_key' => $validated['items'][$i]['idempotency_key'] ?? null,
        ], array_keys($validated['items']));
    }
}
