<?php

namespace App\Actions;

use App\Models\Booking;
use App\Models\BookingGroup;
use App\Webhooks\WebhookOutbox;
use Illuminate\Support\Facades\DB;

class ExpireBookingHolds
{
    /**
     * Called inside the writer's transaction; DELETE rechecks after row locks.
     * Also removes every member of an expired held group that has a member on
     * this resource, wherever its other members are, so a group never expires
     * by halves. Members share one expiry, so they are all expired together.
     * Each removed hold is announced once (hold_expired webhook events): two
     * callers racing on the same rows cannot both delete them.
     */
    public static function handle(int $resourceId): void
    {
        $expired = DB::select("WITH pruned AS (
            DELETE FROM expired_booking_holds
            WHERE resource_id = ? AND created_at < now() - interval '24 hours'
        ), expired AS (
            DELETE FROM bookings WHERE status = 'held' AND expires_at <= now()
              AND (resource_id = ? OR group_id IN (
                SELECT group_id FROM bookings
                WHERE resource_id = ? AND group_id IS NOT NULL AND status = 'held' AND expires_at <= now()))
            RETURNING *
        ), receipts AS (
            INSERT INTO expired_booking_holds (booking_id, resource_id)
            SELECT id, resource_id FROM expired ON CONFLICT DO NOTHING
        ) SELECT * FROM expired", [$resourceId, $resourceId, $resourceId]);

        self::announce($expired);
    }

    /**
     * Expire lapsed holds on every resource, a batch of resources at a time,
     * so hold_expired events go out on time even when nobody writes to the
     * resource. Run by the webhooks:work worker. Returns resources visited.
     */
    public static function sweep(int $limit = 100): int
    {
        $resourceIds = DB::table('bookings')->where('status', 'held')->whereRaw('expires_at <= now()')
            ->distinct()->limit($limit)->pluck('resource_id');
        foreach ($resourceIds as $resourceId) {
            DB::transaction(fn () => self::handle((int) $resourceId));
        }

        return $resourceIds->count();
    }

    /**
     * Record hold_expired events for deleted held rows: one booking event per
     * single hold, one group event per group (whose members all expire together).
     *
     * @param  list<object>  $rows  deleted bookings rows
     */
    public static function announce(array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $tenants = DB::table('resources')->whereIn('id', array_unique(array_column($rows, 'resource_id')))->pluck('tenant_id', 'id');
        $members = collect($rows)->map(fn ($row) => (new Booking)->newFromBuilder((array) $row));

        foreach ($members->whereNull('group_id') as $booking) {
            WebhookOutbox::record((int) $tenants[$booking->resource_id], 'booking.hold_expired',
                ['booking' => WebhookOutbox::booking($booking, 'expired')]);
        }
        foreach ($members->whereNotNull('group_id')->groupBy('group_id') as $groupId => $groupMembers) {
            $group = BookingGroup::find($groupId);
            if ($group === null) {
                continue;
            }
            WebhookOutbox::record((int) $group->tenant_id, 'booking_group.hold_expired',
                ['booking_group' => WebhookOutbox::group($group, $groupMembers, 'expired')]);
        }
    }
}
