<?php

namespace App\Actions;

use App\Exceptions\GroupConflictException;
use App\Exceptions\ResourceInactiveException;
use App\Helpers\BookingRange;
use App\Models\BookingGroup;
use App\Models\Resource;
use App\Webhooks\WebhookOutbox;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class CreateBookingGroup
{
    /**
     * Insert every member in one transaction: all are created or none are.
     *
     * @param  list<array{member: int, resource: resource, resource_id: int, starts_at: Carbon, ends_at: Carbon, metadata: array}>  $members  in request order
     *
     * @throws GroupConflictException
     * @throws ResourceInactiveException
     */
    public function handle(int $tenantId, array $members, ?int $holdSeconds, ?string $idempotencyKey, bool $rejectBlackouts = false): BookingGroup
    {
        try {
            return DB::transaction(function () use ($tenantId, $members, $holdSeconds, $idempotencyKey, $rejectBlackouts) {
                // Same resource order in every writer, so two groups sharing
                // resources wait on each other instead of deadlocking.
                $resourceIds = collect($members)->pluck('resource_id')->unique()->sort()->values()->all();
                foreach ($resourceIds as $resourceId) {
                    Resource::lockActiveForWrite($resourceId);
                }
                foreach ($resourceIds as $resourceId) {
                    ExpireBookingHolds::handle($resourceId);
                }
                if ($idempotencyKey !== null) {
                    $this->releaseExpiredKey($tenantId, $idempotencyKey);
                }

                $group = BookingGroup::create([
                    'tenant_id' => $tenantId,
                    'idempotency_key' => $idempotencyKey,
                    'hold_seconds' => $holdSeconds,
                ]);

                self::insertMembers($group, $members, $holdSeconds);
                if ($rejectBlackouts && ($blackouts = FindGroupConflicts::blackouts($members)) !== []) {
                    throw new GroupConflictException($blackouts);
                }

                $group->refresh();
                WebhookOutbox::record($tenantId, 'booking_group.created', ['booking_group' => WebhookOutbox::group($group)]);

                return $group;
            });
        } catch (QueryException $e) {
            // 23P01: some member overlaps a live booking. Everything rolled back;
            // name every member that clashes, not just the first Postgres hit.
            if ($e->getCode() === '23P01') {
                throw new GroupConflictException(FindGroupConflicts::handle($members, rejectBlackouts: $rejectBlackouts));
            }
            throw $e;
        }
    }

    /**
     * Insert a group's member bookings, in resource then start order so writers
     * that share resources take row locks in the same order. Call inside the
     * caller's transaction; a 23P01 overlap propagates as a QueryException.
     *
     * @param  list<array{member: int, resource: resource, resource_id: int, starts_at: Carbon, ends_at: Carbon, metadata: array}>  $members
     */
    public static function insertMembers(BookingGroup $group, array $members, ?int $holdSeconds): void
    {
        $ordered = collect($members)->sortBy([['resource_id', 'asc'], [fn ($m) => $m['starts_at']->getTimestamp(), 'asc']]);
        foreach ($ordered as $member) {
            DB::insert("INSERT INTO bookings (resource_id, external_type, external_id, during, metadata, status, expires_at,
                    hold_seconds, group_id, group_position, created_at, updated_at)
                VALUES (?, ?, ?, ?::tstzrange, ?, ?, now() + (?::integer * interval '1 second'), ?, ?, ?, now(), now())", [
                $member['resource_id'],
                $member['resource']->external_type,
                $member['resource']->external_id,
                BookingRange::literal($member['starts_at'], $member['ends_at']),
                json_encode((object) $member['metadata']),
                $holdSeconds === null ? 'confirmed' : 'held',
                $holdSeconds,
                $holdSeconds,
                $group->id,
                $member['member'],
            ]);
        }
    }

    /**
     * A key whose group expired may be reused, like a single hold's key: remove
     * the expired members and the empty group so the new group can take the key.
     */
    private function releaseExpiredKey(int $tenantId, string $key): void
    {
        $old = BookingGroup::where('tenant_id', $tenantId)->where('idempotency_key', $key)->lockForUpdate()->first();
        if ($old === null || ! $old->isExpired()) {
            return;
        }
        // Announced like any lapsed hold, so the old group's hold_expired event is not lost.
        ExpireBookingHolds::announce(DB::select("DELETE FROM bookings WHERE group_id = ? AND status = 'held' AND expires_at <= now()
            RETURNING *", [$old->id]));
        $old->delete();
    }
}
