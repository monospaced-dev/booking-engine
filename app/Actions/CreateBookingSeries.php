<?php

namespace App\Actions;

use App\Exceptions\GroupConflictException;
use App\Exceptions\ResourceInactiveException;
use App\Exceptions\SeriesConflictException;
use App\Models\BookingGroup;
use App\Models\BookingSeries;
use App\Models\Resource;
use App\Webhooks\WebhookOutbox;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class CreateBookingSeries
{
    /**
     * Create one confirmed booking group per occurrence, in one transaction.
     *
     * Each occurrence is inserted inside its own savepoint: an overlap (23P01),
     * or a blackout when $rejectBlackouts is set, rolls back only that
     * occurrence, which is then recorded as a conflict and the loop carries on. In all_or_nothing mode any conflict, and in partial
     * mode a series with no booked occurrence, throws and rolls everything
     * back, naming every conflicting occurrence and member.
     *
     * @param  list<list<array{member: int, resource: resource, resource_id: int, starts_at: Carbon, ends_at: Carbon, metadata: array}>>  $occurrences  in request order
     *
     * @throws SeriesConflictException
     * @throws ResourceInactiveException
     */
    public function handle(int $tenantId, string $mode, array $metadata, array $occurrences, string $requestHash, ?string $idempotencyKey, bool $rejectBlackouts = false): BookingSeries
    {
        return DB::transaction(function () use ($tenantId, $mode, $metadata, $occurrences, $requestHash, $idempotencyKey, $rejectBlackouts) {
            // Lock every resource once, in id order, as group writers do, so a
            // series and a group sharing resources cannot deadlock.
            $resourceIds = collect($occurrences)->flatten(1)->pluck('resource_id')->unique()->sort()->values()->all();
            foreach ($resourceIds as $resourceId) {
                Resource::lockActiveForWrite($resourceId);
            }
            foreach ($resourceIds as $resourceId) {
                ExpireBookingHolds::handle($resourceId);
            }

            $series = BookingSeries::create([
                'tenant_id' => $tenantId,
                'idempotency_key' => $idempotencyKey,
                'request_hash' => $requestHash,
                'mode' => $mode,
                'metadata' => (object) $metadata,
                'outcome' => [],
            ]);

            $outcome = [];
            $conflicted = [];
            foreach ($occurrences as $index => $members) {
                try {
                    // Nested transaction = savepoint; a failure rolls back this occurrence only.
                    DB::transaction(function () use ($series, $tenantId, $index, $members, $rejectBlackouts) {
                        $group = BookingGroup::create([
                            'tenant_id' => $tenantId,
                            'series_id' => $series->id,
                            'series_occurrence' => $index,
                        ]);
                        CreateBookingGroup::insertMembers($group, $members, null);
                        if ($rejectBlackouts && ($blackouts = FindGroupConflicts::blackouts($members)) !== []) {
                            throw new GroupConflictException($blackouts);
                        }
                    });
                    $outcome[] = ['occurrence' => $index, 'result' => 'booked', 'conflicts' => []];
                } catch (GroupConflictException $e) {
                    $outcome[] = ['occurrence' => $index, 'result' => 'conflict', 'conflicts' => $e->conflicts];
                    $conflicted[] = ['occurrence' => $index, 'conflicts' => $e->conflicts];
                } catch (QueryException $e) {
                    if ($e->getCode() !== '23P01') {
                        throw $e;
                    }
                    // Checked after the savepoint rolled back, so it sees live bookings
                    // and this series' earlier occurrences, not the failed rows.
                    $conflicts = FindGroupConflicts::handle($members, rejectBlackouts: $rejectBlackouts);
                    $outcome[] = ['occurrence' => $index, 'result' => 'conflict', 'conflicts' => $conflicts];
                    $conflicted[] = ['occurrence' => $index, 'conflicts' => $conflicts];
                }
            }

            $booked = count($occurrences) - count($conflicted);
            if ($conflicted !== [] && ($mode === 'all_or_nothing' || $booked === 0)) {
                throw new SeriesConflictException($conflicted);
            }

            $series->outcome = $outcome;
            $series->save();
            WebhookOutbox::record($tenantId, 'booking_series.created', ['booking_series' => WebhookOutbox::series($series)]);

            return $series;
        });
    }
}
