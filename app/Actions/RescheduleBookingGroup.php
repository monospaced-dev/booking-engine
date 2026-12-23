<?php

namespace App\Actions;

use App\Exceptions\GroupConflictException;
use App\Exceptions\ResourceInactiveException;
use App\Helpers\BookingRange;
use App\Models\Booking;
use App\Models\BookingGroup;
use App\Models\Resource;
use App\Webhooks\WebhookOutbox;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class RescheduleBookingGroup
{
    /**
     * Move every member at once. Postgres checks the overlap constraint row by
     * row, so moving members one at a time would wrongly clash a member's new
     * time with a sibling's old one (shifting colour-then-blowout by 30 minutes).
     * The members are therefore first parked as cancelled, which the constraint
     * ignores, then each is written back with its new time and original status
     * and expiry. Only overlaps with other bookings can fail, and any failure
     * rolls the whole move back. Nothing outside this transaction sees the park.
     *
     * @param  Collection<int, Booking>  $current  the group's locked members
     * @param  array<int, array{starts_at: Carbon, ends_at: Carbon}>  $targets  keyed by booking id
     *
     * @throws GroupConflictException
     * @throws ResourceInactiveException
     */
    public function handle(BookingGroup $group, Collection $current, array $targets, bool $rejectBlackouts = false): void
    {
        $requested = $current->map(fn (Booking $m) => [
            'member' => $m->group_position,
            'resource_id' => $m->resource_id,
            'starts_at' => $targets[$m->id]['starts_at'],
            'ends_at' => $targets[$m->id]['ends_at'],
        ])->sortBy('member')->values()->all();

        try {
            DB::transaction(function () use ($group, $current, $targets, $requested, $rejectBlackouts) {
                $resourceIds = $current->pluck('resource_id')->unique()->sort()->values()->all();
                foreach ($resourceIds as $resourceId) {
                    Resource::lockActiveForWrite($resourceId);
                }
                foreach ($resourceIds as $resourceId) {
                    ExpireBookingHolds::handle($resourceId);
                }

                DB::update("UPDATE bookings SET status = 'cancelled', cancelled_at = clock_timestamp(), expires_at = NULL
                    WHERE group_id = ?", [$group->id]);
                foreach ($current->sortBy([['resource_id', 'asc'], [fn ($m) => $targets[$m->id]['starts_at']->getTimestamp(), 'asc']]) as $member) {
                    DB::update('UPDATE bookings SET during = ?::tstzrange, status = ?, expires_at = ?, cancelled_at = NULL,
                        lock_version = lock_version + 1, updated_at = clock_timestamp() WHERE id = ?', [
                        BookingRange::literal($targets[$member->id]['starts_at'], $targets[$member->id]['ends_at']),
                        $member->status,
                        $member->getRawOriginal('expires_at'),
                        $member->id,
                    ]);
                }
                if ($rejectBlackouts && ($blackouts = FindGroupConflicts::blackouts($requested)) !== []) {
                    throw new GroupConflictException($blackouts);
                }
                DB::update('UPDATE booking_groups SET lock_version = lock_version + 1, updated_at = clock_timestamp() WHERE id = ?', [$group->id]);
                $group->refresh();
                WebhookOutbox::record($group->tenant_id, 'booking_group.rescheduled', ['booking_group' => WebhookOutbox::group($group)]);
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23P01') {
                throw new GroupConflictException(FindGroupConflicts::handle($requested, $current->pluck('id')->all(), $rejectBlackouts));
            }
            throw $e;
        }
    }
}
