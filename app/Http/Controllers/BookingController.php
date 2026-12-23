<?php

namespace App\Http\Controllers;

use App\Actions\CreateBooking;
use App\Actions\RescheduleBooking;
use App\Exceptions\BookingConflictException;
use App\Exceptions\ResourceInactiveException;
use App\Models\Booking;
use App\Models\Resource;
use App\Rules\BookingDuration;
use App\Rules\ExplicitDatetimeOffset;
use App\Rules\FlatMetadata;
use App\Webhooks\WebhookOutbox;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BookingController extends Controller
{
    public function index(Request $request, Resource $resource)
    {
        [$from, $to] = $this->requiredWindow($request, ['include_cancelled' => ['sometimes', 'in:true,false,1,0']]);

        $query = $resource->bookings()->overlapping($from, $to);
        if ($request->boolean('include_cancelled')) {
            $query->where(fn ($q) => $q->active()->orWhere('status', 'cancelled'));
        } else {
            $query->active();
        }
        $bookings = $query->orderByRaw('lower(during)')->orderBy('id')->get();

        // Parse during to starts_at and ends_at fields in json
        foreach ($bookings as $booking) {
            $parsed = $booking->parseDuring($booking->during);
            $booking->starts_at = $parsed['starts_at'];
            $booking->ends_at = $parsed['ends_at'];
        }

        return response()->json(
            $bookings,
            200
        );
    }

    public function store(Request $request, Resource $resource, CreateBooking $createBooking)
    {
        // Metadata is opaque: undo global string trimming/null conversion only
        // for this field, keeping the original JSON types and values.
        $json = json_decode($request->getContent());
        if (is_object($json) && property_exists($json, 'metadata')) {
            $request->merge(['metadata' => json_decode($request->getContent(), true)['metadata']]);
        }

        $validated = $request->validate([
            'starts_at' => ['required', 'date', new ExplicitDatetimeOffset],
            'ends_at' => ['required', 'date', new ExplicitDatetimeOffset, 'after:starts_at', new BookingDuration($request->input('starts_at'))],
            'hold_seconds' => ['sometimes', 'required', 'integer', 'between:60,900'],
            'reject_blackouts' => ['sometimes', 'boolean'],
            'metadata' => ['sometimes', 'array', new FlatMetadata(is_object($json->metadata ?? null))],
        ]);

        $idempotencyKey = $this->idempotencyKey($request);

        // Match the existing INSERT's UTC-second precision and validated metadata.
        $startsAt = Carbon::parse($validated['starts_at'])->utc()->startOfSecond();
        $endsAt = Carbon::parse($validated['ends_at'])->utc()->startOfSecond();
        $metadata = $validated['metadata'] ?? [];
        $holdSeconds = isset($validated['hold_seconds']) ? (int) $validated['hold_seconds'] : null;

        if ($idempotencyKey !== null) {
            $replay = $this->replay($resource, $idempotencyKey, $startsAt, $endsAt, $metadata, $holdSeconds);
            if ($replay !== null) {
                return $replay;
            }
        }

        try {
            $booking = $createBooking->handle(
                resourceId: $resource->id,
                externalType: $resource->external_type,
                externalId: $resource->external_id,
                startsAt: $startsAt,
                endsAt: $endsAt,
                metadata: $metadata,
                idempotencyKey: $idempotencyKey,
                holdSeconds: $holdSeconds,
                rejectBlackouts: $request->boolean('reject_blackouts'),
            );
        } catch (QueryException $e) {
            // SQLSTATE 23505 = unique_violation on (resource_id, idempotency_key) —
            // a concurrent request with the same key won the race.
            if ($e->getCode() === '23505' && $idempotencyKey !== null) {
                $replay = $this->replay($resource, $idempotencyKey, $startsAt, $endsAt, $metadata, $holdSeconds);
                if ($replay !== null) {
                    return $replay;
                }
            }
            throw $e;
        } catch (BookingConflictException $e) {
            // Postgres can check the exclusion constraint before the unique key.
            // The failed INSERT transaction has rolled back; re-read the winner.
            if ($idempotencyKey !== null) {
                $replay = $this->replay($resource, $idempotencyKey, $startsAt, $endsAt, $metadata, $holdSeconds);
                if ($replay !== null) {
                    return $replay;
                }
            }

            return response()->json(['error' => $e->getMessage(), 'message' => $e->getMessage(), 'code' => 'booking_conflict'], 409);
        }

        return $this->bookingResponse($booking, 201);
    }

    private function replay(Resource $resource, string $key, Carbon $startsAt, Carbon $endsAt, array $metadata, ?int $holdSeconds): ?JsonResponse
    {
        $existing = $resource->bookings()->replayable()->where('idempotency_key', $key)->first();
        if ($existing === null) {
            return null;
        }

        $storedMetadata = $existing->metadata ?? [];
        ksort($storedMetadata);
        ksort($metadata);
        $parsed = $existing->parseDuring($existing->during);
        if (! $parsed['starts_at']->equalTo($startsAt) || ! $parsed['ends_at']->equalTo($endsAt)
            || $storedMetadata !== $metadata || $existing->hold_seconds !== $holdSeconds) {
            return $this->idempotencyMismatch('booking');
        }

        $existing->starts_at = $parsed['starts_at'];
        $existing->ends_at = $parsed['ends_at'];

        return $this->bookingResponse($existing);
    }

    private function bookingResponse(Booking $booking, int $status = 200): JsonResponse
    {
        $parsed = $booking->parseDuring($booking->during);
        $booking->starts_at = $parsed['starts_at'];
        $booking->ends_at = $parsed['ends_at'];

        return response()->json($booking, $status)->header('ETag', '"'.$booking->lock_version.'"');
    }

    public function show(Resource $resource, Booking $booking): JsonResponse
    {
        abort_if($booking->resource_id !== $resource->id, 404);

        return $this->bookingResponse($booking);
    }

    public function update(Request $request, Resource $resource, Booking $booking, RescheduleBooking $rescheduleBooking): JsonResponse
    {
        abort_if($booking->resource_id !== $resource->id, 404);
        if ($booking->group_id !== null) {
            return $this->bookingInGroup();
        }
        if (! $request->headers->has('If-Match')) {
            return response()->json(['message' => 'If-Match is required.', 'code' => 'precondition_required'], 428);
        }

        $validated = $request->validate([
            'starts_at' => ['required', 'date', new ExplicitDatetimeOffset],
            'ends_at' => ['required', 'date', new ExplicitDatetimeOffset, 'after:starts_at', new BookingDuration($request->input('starts_at'))],
            'reject_blackouts' => ['sometimes', 'boolean'],
        ]);

        // Accept exactly one strong, quoted version. Invalid/weak/wildcard tags
        // cannot match. Bound the integer before passing it to Postgres.
        $version = $this->ifMatchVersion($request);
        if ($version === false) {
            return $this->preconditionFailed();
        }

        try {
            $updated = $rescheduleBooking->handle($resource->id, $booking->id, $version,
                Carbon::parse($validated['starts_at'])->utc()->startOfSecond(),
                Carbon::parse($validated['ends_at'])->utc()->startOfSecond(),
                $request->boolean('reject_blackouts'));
        } catch (BookingConflictException $e) {
            return response()->json(['error' => $e->getMessage(), 'message' => $e->getMessage(), 'code' => 'booking_conflict'], 409);
        }

        if ($updated === null) {
            // Also handles a hold removed after route binding without turning it
            // into a stale-version response for a booking that no longer exists.
            $current = $resource->bookings()->whereKey($booking->id)->first();
            abort_if($current === null, 404);

            return $current->status === 'cancelled' ? $this->bookingCancelled() : $this->preconditionFailed();
        }

        return $this->bookingResponse($updated);
    }

    public function confirm(Request $request, Resource $resource, string $booking): JsonResponse
    {
        if ($resource->bookings()->whereKey($booking)->whereNotNull('group_id')->exists()) {
            return $this->bookingInGroup();
        }
        $version = null;
        if ($request->headers->has('If-Match')) {
            $version = $this->ifMatchVersion($request);
            if ($version === false) {
                // Resolve ownership before reporting a precondition failure.
                abort_unless($resource->bookings()->whereKey($booking)->exists(), 404);

                return $this->preconditionFailed();
            }
        }

        return DB::transaction(function () use ($resource, $booking, $version) {
            // A deactivated resource cannot gain confirmed time, but a retry of an
            // already-confirmed booking still succeeds below.
            try {
                Resource::lockActiveForWrite($resource->id);
                $inactive = false;
            } catch (ResourceInactiveException) {
                $inactive = true;
            }
            $row = $inactive ? null : DB::selectOne("UPDATE bookings SET status = 'confirmed', expires_at = NULL,
                lock_version = lock_version + 1, updated_at = clock_timestamp()
                WHERE id = ? AND resource_id = ? AND status = 'held' AND expires_at > now()"
                .($version === null ? '' : ' AND lock_version = ?').' RETURNING *',
                $version === null ? [$booking, $resource->id] : [$booking, $resource->id, $version]);
            if ($row !== null) {
                $confirmed = (new Booking)->newFromBuilder((array) $row);
                WebhookOutbox::record($resource->tenant_id, 'booking.confirmed', ['booking' => WebhookOutbox::booking($confirmed)]);

                return $this->bookingResponse($confirmed);
            }
            // Lock fallback reads so concurrent deletes/updates cannot make an
            // already-confirmed success return a stale object or ETag.
            $existing = $resource->bookings()->whereKey($booking)->lockForUpdate()->first();
            if ($existing === null) {
                $expired = DB::table('expired_booking_holds')->where('booking_id', $booking)->where('resource_id', $resource->id)->exists();
                abort_unless($expired, 404);

                return $this->holdExpired();
            }
            if ($version !== null && (string) $existing->lock_version !== $version) {
                return $this->preconditionFailed();
            }
            if ($existing->status === 'confirmed') {
                return $this->bookingResponse($existing);
            }
            if ($existing->status === 'cancelled') {
                return $this->bookingCancelled();
            }
            if ($inactive) {
                throw new ResourceInactiveException;
            }

            return $this->holdExpired();
        });
    }

    /** Group members change only through their group, so it can't drift apart. */
    /**
     * Push a live hold's expiry later by extend_seconds (60-900), never past
     * 30 minutes after the hold was created. Requires If-Match. Every check and
     * the UPDATE run under the row lock, on the database clock.
     */
    public function extend(Request $request, Resource $resource, string $booking): JsonResponse
    {
        return DB::transaction(function () use ($request, $resource, $booking) {
            $row = DB::selectOne('SELECT *, expires_at <= now() AS lapsed FROM bookings WHERE id = ? AND resource_id = ? FOR UPDATE',
                [$booking, $resource->id]);
            if ($row === null) {
                $expired = DB::table('expired_booking_holds')->where('booking_id', $booking)->where('resource_id', $resource->id)->exists();
                abort_unless($expired, 404);

                return $this->holdExpired();
            }
            if ($row->group_id !== null) {
                return $this->bookingInGroup();
            }
            if (! $request->headers->has('If-Match')) {
                return response()->json(['message' => 'If-Match is required.', 'code' => 'precondition_required'], 428);
            }
            $seconds = (int) $request->validate(['extend_seconds' => ['required', 'integer', 'between:60,900']])['extend_seconds'];
            if ($row->status === 'cancelled') {
                return $this->bookingCancelled();
            }
            if ($this->ifMatchVersion($request) !== (string) $row->lock_version) {
                return $this->preconditionFailed();
            }
            if ($row->status !== 'held') {
                return response()->json(['message' => 'Only a held booking can be extended.', 'code' => 'booking_not_held'], 409);
            }
            if ($row->lapsed) {
                return $this->holdExpired();
            }
            Resource::lockActiveForWrite($resource->id);

            $updated = DB::selectOne("UPDATE bookings SET expires_at = expires_at + (?::integer * interval '1 second'),
                    lock_version = lock_version + 1, updated_at = clock_timestamp()
                WHERE id = ? AND date_trunc('second', expires_at + (?::integer * interval '1 second')) <= created_at + (?::integer * interval '1 second')
                RETURNING *", [$seconds, $row->id, $seconds, Booking::MAX_HOLD_LIFETIME_SECONDS]);
            if ($updated === null) {
                throw ValidationException::withMessages(['extend_seconds' => 'A hold may not last more than 30 minutes in total.']);
            }

            return $this->bookingResponse((new Booking)->newFromBuilder((array) $updated));
        });
    }

    private function bookingInGroup(): JsonResponse
    {
        return response()->json([
            'message' => 'This booking belongs to a booking group; change it through the group.',
            'code' => 'booking_in_group',
        ], 409);
    }

    private function bookingCancelled(): JsonResponse
    {
        return response()->json(['message' => 'Booking has been cancelled.', 'code' => 'booking_cancelled'], 409);
    }

    private function holdExpired(): JsonResponse
    {
        return response()->json(['message' => 'Booking hold has expired.', 'code' => 'hold_expired'], 410);
    }

    private function preconditionFailed(): JsonResponse
    {
        return response()->json(['message' => 'Booking version does not match If-Match.', 'code' => 'precondition_failed'], 412);
    }

    /**
     * Soft cancel: the booking stays readable with status 'cancelled' and stops
     * blocking time. Cancelling an already-cancelled booking succeeds unchanged.
     * Optional If-Match is compared in the same parent-scoped UPDATE.
     */
    public function destroy(Request $request, Resource $resource, Booking $booking)
    {
        if ($booking->resource_id !== $resource->id) {
            abort(404);
        }
        if ($booking->group_id !== null) {
            return $this->bookingInGroup();
        }

        $version = null;
        if ($request->headers->has('If-Match')) {
            $version = $this->ifMatchVersion($request);
            if ($version === false) {
                return $this->preconditionFailed();
            }
        }

        return DB::transaction(function () use ($resource, $booking, $version) {
            // PostgreSQL rechecks this predicate after a concurrent UPDATE commits.
            // Never compare against the potentially stale route-bound model version.
            $cancelled = DB::selectOne("UPDATE bookings SET status = 'cancelled', cancelled_at = clock_timestamp(),
                expires_at = NULL, lock_version = lock_version + 1, updated_at = clock_timestamp()
                WHERE id = ? AND resource_id = ? AND status <> 'cancelled'"
                .($version === null ? '' : ' AND lock_version = ?').' RETURNING *',
                $version === null ? [$booking->id, $resource->id] : [$booking->id, $resource->id, $version]);
            if ($cancelled !== null) {
                WebhookOutbox::record($resource->tenant_id, 'booking.cancelled',
                    ['booking' => WebhookOutbox::booking((new Booking)->newFromBuilder((array) $cancelled))]);

                return response()->noContent();
            }

            $current = $resource->bookings()->whereKey($booking->id)->lockForUpdate()->first();
            abort_if($current === null, 404);

            return $current->status === 'cancelled' ? response()->noContent() : $this->preconditionFailed();
        });
    }
}
