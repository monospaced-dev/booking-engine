<?php

namespace App\Actions;

use App\Exceptions\BlackoutConflictException;
use App\Exceptions\BookingConflictException;
use App\Exceptions\ResourceInactiveException;
use App\Helpers\BookingRange;
use App\Models\Blackout;
use App\Models\Booking;
use App\Models\Resource;
use App\Webhooks\WebhookOutbox;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class CreateBooking
{
    /**
     * @throws BookingConflictException
     * @throws BlackoutConflictException
     * @throws ResourceInactiveException
     */
    public function handle(
        int $resourceId,
        string $externalType,
        string $externalId,
        Carbon $startsAt,
        Carbon $endsAt,
        array $metadata = [],
        ?string $idempotencyKey = null,
        ?int $holdSeconds = null,
        bool $rejectBlackouts = false,
    ): Booking {
        $during = BookingRange::literal($startsAt, $endsAt);

        try {
            // Wrapped in DB::transaction() so a failed INSERT rolls back to a
            // savepoint rather than aborting any enclosing transaction
            $row = DB::transaction(function () use ($resourceId, $externalType, $externalId, $during, $metadata, $idempotencyKey, $holdSeconds, $startsAt, $endsAt, $rejectBlackouts) {
                Resource::lockActiveForWrite($resourceId);
                ExpireBookingHolds::handle($resourceId);

                $row = DB::selectOne(
                    'INSERT INTO bookings (resource_id, external_type, external_id, during, metadata, idempotency_key, status, expires_at, hold_seconds, created_at, updated_at)
                 VALUES (?, ?, ?, ?::tstzrange, ?, ?, ?, now() + (?::integer * interval \'1 second\'), ?, now(), now())
                 RETURNING *',
                    [
                        $resourceId,
                        $externalType,
                        $externalId,
                        $during,
                        json_encode((object) $metadata),
                        $idempotencyKey,
                        $holdSeconds === null ? 'confirmed' : 'held',
                        $holdSeconds,
                        $holdSeconds,
                    ]
                );
                if ($rejectBlackouts) {
                    Blackout::assertNone($resourceId, $startsAt, $endsAt);
                }
                WebhookOutbox::forResource($resourceId, 'booking.created',
                    ['booking' => WebhookOutbox::booking((new Booking)->newFromBuilder((array) $row))]);

                return $row;
            });
        } catch (QueryException $e) {
            // SQLSTATE 23P01 = exclusion_violation
            if ($e->getCode() === '23P01') {
                throw new BookingConflictException('Requested time overlaps an existing booking for this resource.');
            }

            throw $e;
        }

        $booking = (new Booking)->newFromBuilder((array) $row);

        $parsed = $booking->parseDuring($row->during);

        $booking->setAttribute('starts_at', $parsed['starts_at']);
        $booking->setAttribute('ends_at', $parsed['ends_at']);

        return $booking;
    }
}
