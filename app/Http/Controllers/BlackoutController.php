<?php

namespace App\Http\Controllers;

use App\Helpers\BookingRange;
use App\Models\Blackout;
use App\Models\Resource;
use App\Rules\BookingDuration;
use App\Rules\ExplicitDatetimeOffset;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class BlackoutController extends Controller
{
    public function index(Request $request, Resource $resource): JsonResponse
    {
        [$from, $to] = $this->requiredWindow($request);

        return response()->json($resource->blackouts()->overlapping($from, $to)
            ->orderByRaw('lower(during)')->orderBy('id')->get());
    }

    public function store(Request $request, Resource $resource): JsonResponse
    {
        $validated = $request->validate([
            'starts_at' => ['required', 'date', new ExplicitDatetimeOffset],
            'ends_at' => ['required', 'date', new ExplicitDatetimeOffset, 'after:starts_at', new BookingDuration($request->input('starts_at'))],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        $key = $this->idempotencyKey($request);
        // Stored at second precision, so compare replays at the same precision.
        $startsAt = Carbon::parse($validated['starts_at'])->utc()->startOfSecond();
        $endsAt = Carbon::parse($validated['ends_at'])->utc()->startOfSecond();
        $note = $validated['note'] ?? null;

        if ($key !== null && ($replay = $this->replay($resource, $key, $startsAt, $endsAt, $note)) !== null) {
            return $replay;
        }

        try {
            // The transaction is also the savepoint that keeps a unique violation
            // from poisoning any enclosing transaction.
            $blackout = DB::transaction(function () use ($resource, $startsAt, $endsAt, $note, $key) {
                Resource::lockActiveForWrite($resource->id);

                return $resource->blackouts()->create([
                    'during' => BookingRange::literal($startsAt, $endsAt),
                    'note' => $note,
                    'idempotency_key' => $key,
                ]);
            });
        } catch (QueryException $e) {
            // 23505: a concurrent request with the same key committed first.
            if ($e->getCode() === '23505' && $key !== null
                && ($replay = $this->replay($resource, $key, $startsAt, $endsAt, $note)) !== null) {
                return $replay;
            }
            throw $e;
        }

        return response()->json($blackout->refresh(), 201);
    }

    private function replay(Resource $resource, string $key, Carbon $startsAt, Carbon $endsAt, ?string $note): ?JsonResponse
    {
        $existing = $resource->blackouts()->where('idempotency_key', $key)->first();
        if ($existing === null) {
            return null;
        }
        $stored = $existing->parseDuring($existing->during);
        if (! $stored['starts_at']->equalTo($startsAt) || ! $stored['ends_at']->equalTo($endsAt) || $existing->note !== $note) {
            return $this->idempotencyMismatch('blackout');
        }

        return response()->json($existing, 200);
    }

    public function destroy(Resource $resource, Blackout $blackout): Response
    {
        if ($blackout->resource_id !== $resource->id) {
            abort(404);
        }
        $blackout->delete();

        return response()->noContent();
    }
}
