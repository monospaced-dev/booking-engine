<?php

namespace App\Http\Controllers;

use App\Actions\CreateBookingGroup;
use App\Actions\RescheduleBookingGroup;
use App\Models\Booking;
use App\Models\BookingGroup;
use App\Models\Resource;
use App\Rules\BookingDuration;
use App\Rules\ExplicitDatetimeOffset;
use App\Rules\FlatMetadata;
use App\Webhooks\WebhookOutbox;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BookingGroupController extends Controller
{
    public const MAX_MEMBERS = 10;

    public function store(Request $request, CreateBookingGroup $createBookingGroup): JsonResponse
    {
        $members = $this->validatedMembers($request, 'resource_id', [
            'hold_seconds' => ['sometimes', 'required', 'integer', 'between:60,900'],
            'reject_blackouts' => ['sometimes', 'boolean'],
        ]);
        $holdSeconds = $request->has('hold_seconds') ? (int) $request->input('hold_seconds') : null;
        $tenantId = $request->attributes->get('tenant_id');

        // All or nothing: every resource must exist in this tenant.
        $resources = Resource::forTenant($tenantId)->whereIn('id', array_column($members, 'resource_id'))->get()->keyBy('id');
        $unknown = [];
        foreach ($members as $member) {
            if (! $resources->has($member['resource_id'])) {
                $unknown["members.{$member['member']}.resource_id"] = 'Unknown resource.';
            }
        }
        if ($unknown !== []) {
            throw ValidationException::withMessages($unknown);
        }
        $this->rejectOverlappingMembers($members);
        foreach ($members as $i => $member) {
            $members[$i]['resource'] = $resources->get($member['resource_id']);
        }

        $key = $this->idempotencyKey($request);
        if ($key !== null && ($replay = $this->replay($tenantId, $key, $members, $holdSeconds)) !== null) {
            return $replay;
        }

        try {
            $group = $createBookingGroup->handle($tenantId, $members, $holdSeconds, $key, $request->boolean('reject_blackouts'));
        } catch (QueryException $e) {
            // 23505: a concurrent request with the same key committed first.
            if ($e->getCode() === '23505' && $key !== null
                && ($replay = $this->replay($tenantId, $key, $members, $holdSeconds)) !== null) {
                return $replay;
            }
            throw $e;
        }

        return $this->groupResponse($group, 201);
    }

    public function show(BookingGroup $group): JsonResponse
    {
        return $this->groupResponse($group);
    }

    /**
     * Reschedule every member atomically. Requires If-Match with the group's
     * lock_version and a new time for each member, sent exactly once.
     */
    public function update(Request $request, BookingGroup $group, RescheduleBookingGroup $rescheduleBookingGroup): JsonResponse
    {
        if (! $request->headers->has('If-Match')) {
            return response()->json(['message' => 'If-Match is required.', 'code' => 'precondition_required'], 428);
        }
        $requested = $this->validatedMembers($request, 'booking_id', [
            'reject_blackouts' => ['sometimes', 'boolean'],
        ]);
        $version = $this->ifMatchVersion($request);
        if ($version === false) {
            return $this->preconditionFailed();
        }

        return DB::transaction(function () use ($request, $group, $requested, $version, $rescheduleBookingGroup) {
            $locked = BookingGroup::whereKey($group->id)->lockForUpdate()->firstOrFail();
            $current = $locked->members()->lockForUpdate()->get();
            $this->assertChangeable($locked, $current);
            if ((string) $locked->lock_version !== $version) {
                throw new HttpResponseException($this->preconditionFailed());
            }

            $ids = $current->pluck('id')->sort()->values()->all();
            $sent = collect($requested)->pluck('booking_id');
            if ($sent->sort()->values()->all() !== $ids || $sent->duplicates()->isNotEmpty()) {
                throw ValidationException::withMessages(['members' => 'Send every member of the group exactly once, by booking_id.']);
            }
            $byId = $current->keyBy('id');
            $targets = [];
            $withResources = [];
            foreach ($requested as $member) {
                $targets[$member['booking_id']] = ['starts_at' => $member['starts_at'], 'ends_at' => $member['ends_at']];
                $withResources[] = $member + ['resource_id' => $byId->get($member['booking_id'])->resource_id];
            }
            $this->rejectOverlappingMembers($withResources);

            $rescheduleBookingGroup->handle($locked, $current, $targets, $request->boolean('reject_blackouts'));

            return $this->groupResponse($locked->refresh());
        });
    }

    public function confirm(Request $request, BookingGroup $group): JsonResponse
    {
        $version = $request->headers->has('If-Match') ? $this->ifMatchVersion($request) : null;
        if ($version === false) {
            return $this->preconditionFailed();
        }

        return DB::transaction(function () use ($group, $version) {
            $locked = BookingGroup::whereKey($group->id)->lockForUpdate()->firstOrFail();
            $members = $locked->members()->lockForUpdate()->get();
            if ($version !== null && (string) $locked->lock_version !== $version) {
                return $this->preconditionFailed();
            }
            if ($members->isNotEmpty() && $members->first()->status === 'confirmed') {
                return $this->groupResponse($locked);
            }
            $this->assertChangeable($locked, $members);

            foreach ($members->pluck('resource_id')->unique()->sort() as $resourceId) {
                Resource::lockActiveForWrite($resourceId);
            }
            $confirmed = DB::update("UPDATE bookings SET status = 'confirmed', expires_at = NULL,
                lock_version = lock_version + 1, updated_at = clock_timestamp()
                WHERE group_id = ? AND status = 'held' AND expires_at > now()", [$locked->id]);
            if ($confirmed !== $members->count()) {
                throw new HttpResponseException($this->holdExpired());
            }
            DB::update('UPDATE booking_groups SET lock_version = lock_version + 1, updated_at = clock_timestamp() WHERE id = ?', [$locked->id]);
            $locked->refresh();
            WebhookOutbox::record($locked->tenant_id, 'booking_group.confirmed', ['booking_group' => WebhookOutbox::group($locked)]);

            return $this->groupResponse($locked);
        });
    }

    /**
     * Push every held member's shared expiry later by extend_seconds (60-900),
     * never past 30 minutes after the group was created. Requires If-Match.
     */
    public function extend(Request $request, BookingGroup $group): JsonResponse
    {
        if (! $request->headers->has('If-Match')) {
            return response()->json(['message' => 'If-Match is required.', 'code' => 'precondition_required'], 428);
        }
        $seconds = (int) $request->validate(['extend_seconds' => ['required', 'integer', 'between:60,900']])['extend_seconds'];
        $version = $this->ifMatchVersion($request);
        if ($version === false) {
            return $this->preconditionFailed();
        }

        return DB::transaction(function () use ($group, $seconds, $version) {
            $locked = BookingGroup::whereKey($group->id)->lockForUpdate()->firstOrFail();
            $members = $locked->members()->lockForUpdate()->get();
            if ($members->isNotEmpty() && $members->first()->status === 'cancelled') {
                throw new HttpResponseException(response()->json(['message' => 'Booking group has been cancelled.', 'code' => 'booking_cancelled'], 409));
            }
            if ((string) $locked->lock_version !== $version) {
                return $this->preconditionFailed();
            }
            if ($members->isNotEmpty() && $members->first()->status === 'confirmed') {
                return response()->json(['message' => 'Only a held booking group can be extended.', 'code' => 'booking_not_held'], 409);
            }
            $this->assertChangeable($locked, $members);
            foreach ($members->pluck('resource_id')->unique()->sort() as $resourceId) {
                Resource::lockActiveForWrite($resourceId);
            }

            $extended = DB::update("UPDATE bookings SET expires_at = expires_at + (?::integer * interval '1 second'),
                    lock_version = lock_version + 1, updated_at = clock_timestamp()
                WHERE group_id = ? AND status = 'held' AND expires_at > now()
                  AND date_trunc('second', expires_at + (?::integer * interval '1 second')) <= created_at + (?::integer * interval '1 second')",
                [$seconds, $locked->id, $seconds, Booking::MAX_HOLD_LIFETIME_SECONDS]);
            if ($extended !== $members->count()) {
                // Members share one expiry and creation time, so a partial count
                // can only mean the cap; roll the partial update back.
                throw ValidationException::withMessages(['extend_seconds' => 'A hold may not last more than 30 minutes in total.']);
            }
            DB::update('UPDATE booking_groups SET lock_version = lock_version + 1, updated_at = clock_timestamp() WHERE id = ?', [$locked->id]);

            return $this->groupResponse($locked->refresh());
        });
    }

    /**
     * Soft-cancel every member; the slots free immediately. Cancelling a
     * cancelled or expired group succeeds unchanged. Optional If-Match.
     */
    public function destroy(Request $request, BookingGroup $group): Response|JsonResponse
    {
        $version = $request->headers->has('If-Match') ? $this->ifMatchVersion($request) : null;
        if ($version === false) {
            return $this->preconditionFailed();
        }

        return DB::transaction(function () use ($group, $version) {
            $locked = BookingGroup::whereKey($group->id)->lockForUpdate()->firstOrFail();
            $members = $locked->members()->lockForUpdate()->get();
            if ($members->isEmpty() || $members->every(fn (Booking $m) => $m->status === 'cancelled')) {
                return response()->noContent();
            }
            if ($version !== null && (string) $locked->lock_version !== $version) {
                return $this->preconditionFailed();
            }
            DB::update("UPDATE bookings SET status = 'cancelled', cancelled_at = clock_timestamp(), expires_at = NULL,
                lock_version = lock_version + 1, updated_at = clock_timestamp()
                WHERE group_id = ? AND status <> 'cancelled'", [$locked->id]);
            DB::update('UPDATE booking_groups SET lock_version = lock_version + 1, updated_at = clock_timestamp() WHERE id = ?', [$locked->id]);
            $locked->refresh();
            WebhookOutbox::record($locked->tenant_id, 'booking_group.cancelled', ['booking_group' => WebhookOutbox::group($locked)]);

            return response()->noContent();
        });
    }

    /**
     * Validate members[] and return them normalised in request order:
     * member index, the id field, UTC-second times and flat metadata.
     *
     * @return list<array<string, mixed>>
     */
    private function validatedMembers(Request $request, string $idField, array $extraRules = []): array
    {
        // Metadata is opaque: restore its raw JSON values (no global trimming or
        // empty-string conversion), as single bookings do.
        $raw = json_decode($request->getContent());
        $input = $request->input('members');
        if (is_array($input) && is_object($raw) && is_array($raw->members ?? null)) {
            foreach ($raw->members as $i => $rawMember) {
                if (is_object($rawMember) && property_exists($rawMember, 'metadata') && is_array($input[$i] ?? null)) {
                    $input[$i]['metadata'] = json_decode(json_encode($rawMember->metadata), true);
                }
            }
            $request->merge(['members' => $input]);
        }

        $rules = ['members' => ['required', 'array', 'list', 'min:1', 'max:'.self::MAX_MEMBERS]] + $extraRules;
        foreach (array_slice(is_array($input) ? $input : [], 0, self::MAX_MEMBERS, true) as $i => $member) {
            $rules["members.$i"] = ['required', 'array'];
            $rules["members.$i.$idField"] = ['required', function ($attribute, $value, $fail) {
                if (! is_int($value) || $value < 1) {
                    $fail('The :attribute must be a positive integer.');
                }
            }];
            $rules["members.$i.starts_at"] = ['required', 'date', new ExplicitDatetimeOffset];
            $rules["members.$i.ends_at"] = ['required', 'date', new ExplicitDatetimeOffset, "after:members.$i.starts_at",
                new BookingDuration(is_array($member) ? ($member['starts_at'] ?? null) : null)];
            if ($idField === 'resource_id') {
                $rawMember = is_object($raw) && is_array($raw->members ?? null) ? ($raw->members[$i] ?? null) : null;
                $isObject = is_object($rawMember) && is_object($rawMember->metadata ?? null);
                $rules["members.$i.metadata"] = ['sometimes', 'array', new FlatMetadata($isObject)];
            }
        }
        $validated = $request->validate($rules);

        return array_map(fn (int $i) => [
            'member' => $i,
            $idField => $validated['members'][$i][$idField],
            'starts_at' => Carbon::parse($validated['members'][$i]['starts_at'])->utc()->startOfSecond(),
            'ends_at' => Carbon::parse($validated['members'][$i]['ends_at'])->utc()->startOfSecond(),
            'metadata' => $validated['members'][$i]['metadata'] ?? [],
        ], array_keys($validated['members']));
    }

    /** Two members may not overlap each other on the same resource. */
    private function rejectOverlappingMembers(array $members): void
    {
        foreach ($members as $a) {
            foreach ($members as $b) {
                if ($b['member'] > $a['member'] && $a['resource_id'] === $b['resource_id']
                    && $a['starts_at'] < $b['ends_at'] && $b['starts_at'] < $a['ends_at']) {
                    throw ValidationException::withMessages([
                        "members.{$b['member']}.starts_at" => "Overlaps member {$a['member']} on the same resource.",
                    ]);
                }
            }
        }
    }

    /** Throws the response for a group that can no longer be changed. */
    private function assertChangeable(BookingGroup $group, $members): void
    {
        if ($members->isNotEmpty() && $members->first()->status === 'cancelled') {
            throw new HttpResponseException(response()->json(['message' => 'Booking group has been cancelled.', 'code' => 'booking_cancelled'], 409));
        }
        if ($group->isExpired()) {
            throw new HttpResponseException($this->holdExpired());
        }
    }

    private function replay(int $tenantId, string $key, array $members, ?int $holdSeconds): ?JsonResponse
    {
        $existing = BookingGroup::where('tenant_id', $tenantId)->where('idempotency_key', $key)->first();
        if ($existing === null || $existing->isExpired()) {
            return null;
        }
        $stored = $existing->members()->get();
        $matches = $existing->hold_seconds === $holdSeconds && $stored->count() === count($members);
        foreach ($members as $i => $member) {
            $row = $stored->get($i);
            if (! $matches || $row === null) {
                $matches = false;
                break;
            }
            $range = $row->parseDuring($row->during);
            $storedMetadata = $row->metadata ?? [];
            $requestMetadata = $member['metadata'];
            ksort($storedMetadata);
            ksort($requestMetadata);
            $matches = $row->resource_id === $member['resource_id'] && $range['starts_at']->equalTo($member['starts_at'])
                && $range['ends_at']->equalTo($member['ends_at']) && $storedMetadata === $requestMetadata;
        }

        return $matches ? $this->groupResponse($existing) : $this->idempotencyMismatch('booking group');
    }

    private function groupResponse(BookingGroup $group, int $status = 200): JsonResponse
    {
        return response()->json($group->toApi(), $status)->header('ETag', '"'.$group->lock_version.'"');
    }

    private function holdExpired(): JsonResponse
    {
        return response()->json(['message' => 'Booking group hold has expired.', 'code' => 'hold_expired'], 410);
    }

    private function preconditionFailed(): JsonResponse
    {
        return response()->json(['message' => 'Booking group version does not match If-Match.', 'code' => 'precondition_failed'], 412);
    }
}
