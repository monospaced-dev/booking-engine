<?php

namespace App\Actions;

use App\Models\Booking;
use Carbon\Carbon;

class FindGroupConflicts
{
    /**
     * Which requested members overlap a live booking, so a 409 can name every
     * clash at once. Runs after the failed write has rolled back.
     *
     * @param  list<array{member: int, resource_id: int, starts_at: Carbon, ends_at: Carbon}>  $members
     * @param  list<int>  $excludeBookingIds  the group's own rows, when rescheduling
     * @return list<array{member: int, resource_id: int}>
     */
    public static function handle(array $members, array $excludeBookingIds = []): array
    {
        $conflicts = [];
        foreach ($members as $member) {
            $clash = Booking::where('resource_id', $member['resource_id'])->active()
                ->overlapping($member['starts_at'], $member['ends_at'])
                ->when($excludeBookingIds !== [], fn ($query) => $query->whereNotIn('id', $excludeBookingIds))
                ->exists();
            if ($clash) {
                $conflicts[] = ['member' => $member['member'], 'resource_id' => $member['resource_id']];
            }
        }

        return $conflicts;
    }
}
