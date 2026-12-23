<?php

namespace App\Actions;

use App\Models\Blackout;
use App\Models\Booking;
use Carbon\Carbon;

class FindGroupConflicts
{
    /** Marks a conflict caused by a blackout; a booking overlap carries no reason. */
    public const BLACKOUT = 'blackout';

    /**
     * Which requested members overlap a live booking, so a 409 can name every
     * clash at once. Runs after the failed write has rolled back. With
     * $rejectBlackouts, members that clash only with a blackout are named too.
     *
     * @param  list<array{member: int, resource_id: int, starts_at: Carbon, ends_at: Carbon}>  $members
     * @param  list<int>  $excludeBookingIds  the group's own rows, when rescheduling
     * @return list<array{member: int, resource_id: int, reason?: string}>
     */
    public static function handle(array $members, array $excludeBookingIds = [], bool $rejectBlackouts = false): array
    {
        $conflicts = [];
        foreach ($members as $member) {
            $clash = Booking::where('resource_id', $member['resource_id'])->active()
                ->overlapping($member['starts_at'], $member['ends_at'])
                ->when($excludeBookingIds !== [], fn ($query) => $query->whereNotIn('id', $excludeBookingIds))
                ->exists();
            if ($clash) {
                $conflicts[] = ['member' => $member['member'], 'resource_id' => $member['resource_id']];
            } elseif ($rejectBlackouts) {
                array_push($conflicts, ...self::blackouts([$member]));
            }
        }

        return $conflicts;
    }

    /**
     * Which requested members overlap a blackout. Writers call this after their
     * rows are in, inside the same transaction, so overlaps with bookings and
     * idempotent retries are settled first.
     *
     * @param  list<array{member: int, resource_id: int, starts_at: Carbon, ends_at: Carbon}>  $members
     * @return list<array{member: int, resource_id: int, reason: string}>
     */
    public static function blackouts(array $members): array
    {
        $conflicts = [];
        foreach ($members as $member) {
            if (Blackout::where('resource_id', $member['resource_id'])->overlapping($member['starts_at'], $member['ends_at'])->exists()) {
                $conflicts[] = ['member' => $member['member'], 'resource_id' => $member['resource_id'], 'reason' => self::BLACKOUT];
            }
        }

        return $conflicts;
    }

    /** True when there are conflicts and every one of them is a blackout. */
    public static function onlyBlackouts(array $conflicts): bool
    {
        return $conflicts !== [] && array_filter($conflicts, fn ($c) => ($c['reason'] ?? null) !== self::BLACKOUT) === [];
    }
}
