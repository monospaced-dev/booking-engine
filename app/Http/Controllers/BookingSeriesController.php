<?php

namespace App\Http\Controllers;

use App\Actions\CreateBookingSeries;
use App\Models\BookingSeries;
use App\Models\Resource;
use App\Rules\BookingDuration;
use App\Rules\ExplicitDatetimeOffset;
use App\Rules\FlatMetadata;
use App\Webhooks\WebhookOutbox;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Standing appointments and other repeats. The client expands its own rule
 * into explicit occurrences; the engine books each one as a confirmed booking
 * group and links them, so they can be read and cancelled together.
 */
class BookingSeriesController extends Controller
{
    public function store(Request $request, CreateBookingSeries $createBookingSeries): JsonResponse
    {
        [$mode, $metadata, $occurrences] = $this->validated($request);
        $tenantId = $request->attributes->get('tenant_id');

        // Every resource must exist in this tenant; name each unknown one.
        $ids = collect($occurrences)->flatten(1)->pluck('resource_id')->unique()->all();
        $resources = Resource::forTenant($tenantId)->whereIn('id', $ids)->get()->keyBy('id');
        $unknown = [];
        foreach ($occurrences as $o => $members) {
            foreach ($members as $member) {
                if (! $resources->has($member['resource_id'])) {
                    $unknown["occurrences.$o.members.{$member['member']}.resource_id"] = 'Unknown resource.';
                }
            }
        }
        if ($unknown !== []) {
            throw ValidationException::withMessages($unknown);
        }
        $this->rejectOverlaps($occurrences);
        foreach ($occurrences as $o => $members) {
            foreach ($members as $i => $member) {
                $occurrences[$o][$i]['resource'] = $resources->get($member['resource_id']);
            }
        }

        $hash = $this->requestHash($mode, $metadata, $occurrences);
        $key = $this->idempotencyKey($request);
        if ($key !== null && ($replay = $this->replay($tenantId, $key, $hash)) !== null) {
            return $replay;
        }

        try {
            $series = $createBookingSeries->handle($tenantId, $mode, $metadata, $occurrences, $hash, $key, $request->boolean('reject_blackouts'));
        } catch (QueryException $e) {
            // 23505: a concurrent request with the same key committed first.
            if ($e->getCode() === '23505' && $key !== null && ($replay = $this->replay($tenantId, $key, $hash)) !== null) {
                return $replay;
            }
            throw $e;
        }

        return $this->seriesResponse($series->refresh(), 201);
    }

    public function show(BookingSeries $series): JsonResponse
    {
        return $this->seriesResponse($series);
    }

    /**
     * Soft-cancel occurrences. With from_occurrence, every occurrence from that
     * index on; without it, every occurrence that has not started yet, so past
     * visits stay as history. Occurrences already cancelled are left alone.
     * Optional If-Match compares the series' lock_version.
     */
    public function destroy(Request $request, BookingSeries $series): Response|JsonResponse
    {
        $from = $request->validate([
            'from_occurrence' => ['sometimes', 'integer', 'between:0,'.(BookingSeries::MAX_OCCURRENCES - 1)],
        ])['from_occurrence'] ?? null;
        $version = $request->headers->has('If-Match') ? $this->ifMatchVersion($request) : null;
        if ($version === false) {
            return $this->preconditionFailed();
        }

        return DB::transaction(function () use ($series, $from, $version) {
            $locked = BookingSeries::whereKey($series->id)->lockForUpdate()->firstOrFail();
            if ($version !== null && (string) $locked->lock_version !== $version) {
                return $this->preconditionFailed();
            }

            $targets = $from !== null
                ? DB::select('SELECT g.id, g.series_occurrence FROM booking_groups g
                    WHERE g.series_id = ? AND g.series_occurrence >= ?
                    ORDER BY g.id FOR UPDATE', [$locked->id, (int) $from])
                : DB::select('SELECT g.id, g.series_occurrence FROM booking_groups g
                    WHERE g.series_id = ?
                      AND (SELECT min(lower(b.during)) FROM bookings b WHERE b.group_id = g.id) > now()
                    ORDER BY g.id FOR UPDATE', [$locked->id]);
            $groupIds = array_map(fn ($row) => (int) $row->id, $targets);
            if ($groupIds === []) {
                return response()->noContent();
            }

            $placeholders = implode(',', array_fill(0, count($groupIds), '?'));
            $changed = DB::select("UPDATE bookings SET status = 'cancelled', cancelled_at = clock_timestamp(), expires_at = NULL,
                    lock_version = lock_version + 1, updated_at = clock_timestamp()
                WHERE group_id IN ($placeholders) AND status <> 'cancelled'
                RETURNING group_id", $groupIds);
            $changedGroups = array_values(array_unique(array_map(fn ($row) => (int) $row->group_id, $changed)));
            if ($changedGroups === []) {
                return response()->noContent();
            }

            $placeholders = implode(',', array_fill(0, count($changedGroups), '?'));
            DB::update("UPDATE booking_groups SET lock_version = lock_version + 1, updated_at = clock_timestamp()
                WHERE id IN ($placeholders)", $changedGroups);
            DB::update('UPDATE booking_series SET lock_version = lock_version + 1, updated_at = clock_timestamp() WHERE id = ?', [$locked->id]);
            $locked->refresh();

            $cancelledOccurrences = [];
            foreach ($targets as $row) {
                if (in_array((int) $row->id, $changedGroups, true)) {
                    $cancelledOccurrences[] = (int) $row->series_occurrence;
                }
            }
            sort($cancelledOccurrences);
            WebhookOutbox::record($locked->tenant_id, 'booking_series.cancelled',
                ['booking_series' => WebhookOutbox::series($locked, $cancelledOccurrences)]);

            return response()->noContent();
        });
    }

    /**
     * Validate the body and return [mode, metadata, occurrences], each occurrence
     * a list of members normalised like group members (index, resource_id,
     * UTC-second times, flat metadata).
     *
     * @return array{0: string, 1: array, 2: list<list<array<string, mixed>>>}
     */
    private function validated(Request $request): array
    {
        // Metadata is opaque: restore raw JSON values (no trimming or empty-string
        // conversion), as single bookings and groups do.
        $raw = json_decode($request->getContent());
        $input = $request->input('occurrences');
        if (is_array($input) && is_object($raw) && is_array($raw->occurrences ?? null)) {
            foreach ($raw->occurrences as $o => $rawOccurrence) {
                if (! is_object($rawOccurrence) || ! is_array($rawOccurrence->members ?? null) || ! is_array($input[$o]['members'] ?? null)) {
                    continue;
                }
                foreach ($rawOccurrence->members as $i => $rawMember) {
                    if (is_object($rawMember) && property_exists($rawMember, 'metadata') && is_array($input[$o]['members'][$i] ?? null)) {
                        $input[$o]['members'][$i]['metadata'] = json_decode(json_encode($rawMember->metadata), true);
                    }
                }
            }
            $request->merge(['occurrences' => $input]);
        }
        if (is_object($raw) && property_exists($raw, 'metadata')) {
            $request->merge(['metadata' => json_decode(json_encode($raw->metadata), true)]);
        }

        $rules = [
            'mode' => ['sometimes', 'string', 'in:partial,all_or_nothing'],
            'reject_blackouts' => ['sometimes', 'boolean'],
            'metadata' => ['sometimes', 'array', new FlatMetadata(is_object($raw) && is_object($raw->metadata ?? null))],
            'occurrences' => ['required', 'array', 'list', 'min:1', 'max:'.BookingSeries::MAX_OCCURRENCES],
        ];
        foreach (array_slice(is_array($input) ? $input : [], 0, BookingSeries::MAX_OCCURRENCES, true) as $o => $occurrence) {
            $rules["occurrences.$o"] = ['required', 'array'];
            $rules["occurrences.$o.members"] = ['required', 'array', 'list', 'min:1', 'max:'.BookingGroupController::MAX_MEMBERS];
            $members = is_array($occurrence) && is_array($occurrence['members'] ?? null) ? $occurrence['members'] : [];
            foreach (array_slice($members, 0, BookingGroupController::MAX_MEMBERS, true) as $i => $member) {
                $prefix = "occurrences.$o.members.$i";
                $rules[$prefix] = ['required', 'array'];
                $rules["$prefix.resource_id"] = ['required', function ($attribute, $value, $fail) {
                    if (! is_int($value) || $value < 1) {
                        $fail('The :attribute must be a positive integer.');
                    }
                }];
                $rules["$prefix.starts_at"] = ['required', 'date', new ExplicitDatetimeOffset];
                $rules["$prefix.ends_at"] = ['required', 'date', new ExplicitDatetimeOffset, "after:$prefix.starts_at",
                    new BookingDuration(is_array($member) ? ($member['starts_at'] ?? null) : null)];
                $rawMember = is_object($raw) && is_array($raw->occurrences ?? null) && is_object($raw->occurrences[$o] ?? null)
                    && is_array($raw->occurrences[$o]->members ?? null) ? ($raw->occurrences[$o]->members[$i] ?? null) : null;
                $isObject = is_object($rawMember) && is_object($rawMember->metadata ?? null);
                $rules["$prefix.metadata"] = ['sometimes', 'array', new FlatMetadata($isObject)];
            }
        }
        $validated = $request->validate($rules);

        $occurrences = [];
        foreach ($validated['occurrences'] as $o => $occurrence) {
            foreach ($occurrence['members'] as $i => $member) {
                $occurrences[$o][] = [
                    'member' => $i,
                    'resource_id' => $member['resource_id'],
                    'starts_at' => Carbon::parse($member['starts_at'])->utc()->startOfSecond(),
                    'ends_at' => Carbon::parse($member['ends_at'])->utc()->startOfSecond(),
                    'metadata' => $member['metadata'] ?? [],
                ];
            }
        }

        // The whole series must fit in the same 366-day window that lists use.
        $all = collect($occurrences)->flatten(1);
        $first = $all->min(fn ($m) => $m['starts_at']->getTimestamp());
        $last = $all->max(fn ($m) => $m['ends_at']->getTimestamp());
        if ($last - $first > self::MAX_WINDOW_SECONDS) {
            throw ValidationException::withMessages(['occurrences' => 'A series may not span more than 366 days.']);
        }

        return [$validated['mode'] ?? 'partial', $validated['metadata'] ?? [], $occurrences];
    }

    /**
     * No two members anywhere in the series may overlap on one resource: within
     * an occurrence that is a malformed group, across occurrences a malformed
     * series. Either way the client's expansion is wrong, so 422 rather than a
     * conflict.
     */
    private function rejectOverlaps(array $occurrences): void
    {
        $byResource = [];
        foreach ($occurrences as $o => $members) {
            foreach ($members as $member) {
                $byResource[$member['resource_id']][] = ['occurrence' => $o] + $member;
            }
        }
        foreach ($byResource as $members) {
            usort($members, fn ($a, $b) => [$a['starts_at']->getTimestamp(), $a['occurrence'], $a['member']]
                <=> [$b['starts_at']->getTimestamp(), $b['occurrence'], $b['member']]);
            // Sorted by start, any overlap shows up between neighbours.
            for ($k = 1; $k < count($members); $k++) {
                $prev = $members[$k - 1];
                $cur = $members[$k];
                if ($cur['starts_at'] < $prev['ends_at']) {
                    [$a, $b] = [$prev['occurrence'], $prev['member']] <= [$cur['occurrence'], $cur['member']] ? [$prev, $cur] : [$cur, $prev];
                    throw ValidationException::withMessages([
                        "occurrences.{$b['occurrence']}.members.{$b['member']}.starts_at" => "Overlaps occurrence {$a['occurrence']} member {$a['member']} on the same resource.",
                    ]);
                }
            }
        }
    }

    /** Fingerprint of the normalised request, for idempotent replay. */
    private function requestHash(string $mode, array $metadata, array $occurrences): string
    {
        ksort($metadata);
        $shape = ['mode' => $mode, 'metadata' => $metadata, 'occurrences' => array_map(fn ($members) => array_map(function ($m) {
            $meta = $m['metadata'];
            ksort($meta);

            return [$m['resource_id'], $m['starts_at']->getTimestamp(), $m['ends_at']->getTimestamp(), $meta];
        }, $members), $occurrences)];

        return hash('sha256', json_encode($shape));
    }

    private function replay(int $tenantId, string $key, string $hash): ?JsonResponse
    {
        $existing = BookingSeries::where('tenant_id', $tenantId)->where('idempotency_key', $key)->first();
        if ($existing === null) {
            return null;
        }

        return hash_equals($existing->request_hash, $hash)
            ? $this->seriesResponse($existing)
            : $this->idempotencyMismatch('booking series');
    }

    private function seriesResponse(BookingSeries $series, int $status = 200): JsonResponse
    {
        return response()->json($series->toApi(), $status)->header('ETag', '"'.$series->lock_version.'"');
    }

    private function preconditionFailed(): JsonResponse
    {
        return response()->json(['message' => 'Booking series version does not match If-Match.', 'code' => 'precondition_failed'], 412);
    }
}
