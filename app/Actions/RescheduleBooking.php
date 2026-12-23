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

class RescheduleBooking
{
    /**
     * Returns null when no live booking with this id and version exists: the
     * caller tells missing, cancelled and stale apart. Cancelled bookings never move.
     *
     * @throws BookingConflictException
     * @throws BlackoutConflictException
     * @throws ResourceInactiveException
     */
    public function handle(int $resourceId, int $bookingId, string $version, Carbon $startsAt, Carbon $endsAt, bool $rejectBlackouts = false): ?Booking
    {
        try {
            // A savepoint also protects callers inside an enclosing transaction.
            $row = DB::transaction(function () use ($resourceId, $bookingId, $version, $startsAt, $endsAt, $rejectBlackouts) {
                Resource::lockActiveForWrite($resourceId);
                ExpireBookingHolds::handle($resourceId);

                $row = DB::selectOne(
                    'UPDATE bookings SET during = ?::tstzrange, updated_at = clock_timestamp(), lock_version = lock_version + 1
                 WHERE id = ? AND resource_id = ? AND lock_version = ? AND status <> \'cancelled\'
                 RETURNING *',
                    [BookingRange::literal($startsAt, $endsAt), $bookingId, $resourceId, $version],
                );
                if ($row !== null) {
                    if ($rejectBlackouts) {
                        Blackout::assertNone($resourceId, $startsAt, $endsAt);
                    }
                    WebhookOutbox::forResource($resourceId, 'booking.rescheduled',
                        ['booking' => WebhookOutbox::booking((new Booking)->newFromBuilder((array) $row))]);
                }

                return $row;
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23P01') {
                throw new BookingConflictException('Requested time overlaps an existing booking for this resource.');
            }
            throw $e;
        }

        return $row === null ? null : (new Booking)->newFromBuilder((array) $row);
    }
}
