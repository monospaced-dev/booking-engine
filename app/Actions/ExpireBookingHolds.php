<?php

namespace App\Actions;

use Illuminate\Support\Facades\DB;

class ExpireBookingHolds
{
    /**
     * Called inside the writer's transaction; DELETE rechecks after row locks.
     * Also removes every member of an expired held group that has a member on
     * this resource, wherever its other members are, so a group never expires
     * by halves. Members share one expiry, so they are all expired together.
     */
    public static function handle(int $resourceId): void
    {
        DB::statement("WITH pruned AS (
            DELETE FROM expired_booking_holds
            WHERE resource_id = ? AND created_at < now() - interval '24 hours'
        ), expired AS (
            DELETE FROM bookings WHERE status = 'held' AND expires_at <= now()
              AND (resource_id = ? OR group_id IN (
                SELECT group_id FROM bookings
                WHERE resource_id = ? AND group_id IS NOT NULL AND status = 'held' AND expires_at <= now()))
            RETURNING id, resource_id
        ) INSERT INTO expired_booking_holds (booking_id, resource_id)
          SELECT id, resource_id FROM expired ON CONFLICT DO NOTHING", [$resourceId, $resourceId, $resourceId]);
    }
}
