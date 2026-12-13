<?php

namespace App\Webhooks;

use App\Models\Booking;
use App\Models\BookingGroup;
use App\Models\BookingSeries;
use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * Records webhook events. Call inside the transaction that makes the change:
 * the event and its deliveries commit or roll back together with it. Nothing
 * is sent here; the webhooks:work worker sends pending deliveries.
 */
class WebhookOutbox
{
    /** Events an endpoint may subscribe to. */
    public const EVENTS = [
        'booking.created',
        'booking.confirmed',
        'booking.rescheduled',
        'booking.cancelled',
        'booking.hold_expired',
        'booking_group.created',
        'booking_group.confirmed',
        'booking_group.rescheduled',
        'booking_group.cancelled',
        'booking_group.hold_expired',
        'booking_series.created',
        'booking_series.cancelled',
    ];

    /** Sent only by POST /webhooks/{id}/test, to that one endpoint. */
    public const TEST_EVENT = 'webhook.test';

    /**
     * Write one event and a pending delivery for each active endpoint of the
     * tenant subscribed to its type. Writes nothing when no endpoint listens.
     */
    public static function record(int $tenantId, string $type, array $data): void
    {
        DB::statement('WITH targets AS (
                SELECT id FROM webhook_endpoints
                WHERE tenant_id = ? AND disabled_at IS NULL AND events @> jsonb_build_array(?::text)
            ), event AS (
                INSERT INTO webhook_events (tenant_id, type, payload)
                SELECT ?, ?, ?::jsonb WHERE EXISTS (SELECT 1 FROM targets)
                RETURNING id
            )
            INSERT INTO webhook_deliveries (event_id, endpoint_id, next_attempt_at)
            SELECT event.id, targets.id, clock_timestamp() FROM event CROSS JOIN targets',
            [$tenantId, $type, $tenantId, $type, json_encode($data)]);
    }

    /** Record for the tenant that owns a resource. */
    public static function forResource(int $resourceId, string $type, array $data): void
    {
        $tenantId = (int) DB::table('resources')->where('id', $resourceId)->value('tenant_id');
        self::record($tenantId, $type, $data);
    }

    /** One event for one endpoint, whatever it subscribes to. Returns the event's public id. */
    public static function test(int $tenantId, int $endpointId): string
    {
        $row = DB::selectOne('WITH event AS (
                INSERT INTO webhook_events (tenant_id, type, payload) VALUES (?, ?, ?::jsonb)
                RETURNING id, uuid
            ), delivery AS (
                INSERT INTO webhook_deliveries (event_id, endpoint_id, next_attempt_at)
                SELECT id, ?, clock_timestamp() FROM event
            )
            SELECT uuid FROM event',
            [$tenantId, self::TEST_EVENT, json_encode(['webhook_id' => $endpointId]), $endpointId]);

        return $row->uuid;
    }

    /**
     * What a booking event says about a booking: identity, status and times.
     * Metadata is left out on purpose: receivers fetch it with their own key.
     */
    public static function booking(Booking $booking, ?string $status = null): array
    {
        $booking->withRange();

        return [
            'id' => (int) $booking->id,
            'resource_id' => (int) $booking->resource_id,
            'external_type' => $booking->external_type,
            'external_id' => (string) $booking->external_id,
            'status' => $status ?? $booking->status,
            'starts_at' => self::time($booking->starts_at),
            'ends_at' => self::time($booking->ends_at),
            'expires_at' => self::time($booking->expires_at),
            'cancelled_at' => self::time($booking->cancelled_at),
            'group_id' => $booking->group_id === null ? null : (int) $booking->group_id,
            'lock_version' => (int) $booking->lock_version,
        ];
    }

    /** @param  iterable<Booking>|null  $members  defaults to the group's current members */
    public static function group(BookingGroup $group, ?iterable $members = null, ?string $status = null): array
    {
        $members = collect($members ?? $group->members()->get())->sortBy('group_position')->values();
        $status ??= $members->first()?->status;

        return [
            'id' => (int) $group->id,
            'status' => $status,
            'expires_at' => self::time($members->first()?->expires_at),
            'lock_version' => (int) $group->lock_version,
            'series_id' => $group->series_id === null ? null : (int) $group->series_id,
            'series_occurrence' => $group->series_occurrence === null ? null : (int) $group->series_occurrence,
            'members' => $members->map(fn (Booking $m) => self::booking($m, $status === 'expired' ? 'expired' : null))->all(),
        ];
    }

    /**
     * What a series event says: the series and, per occurrence, its result and
     * group (or null when it conflicted). Metadata is left out, as for bookings.
     *
     * @param  list<int>|null  $only  occurrences to include; null for all
     */
    public static function series(BookingSeries $series, ?array $only = null): array
    {
        $groups = $series->groups()->get()->keyBy('series_occurrence');
        $occurrences = [];
        foreach ($series->outcome as $entry) {
            if ($only !== null && ! in_array($entry['occurrence'], $only, true)) {
                continue;
            }
            $group = $groups->get($entry['occurrence']);
            $occurrences[] = [
                'occurrence' => $entry['occurrence'],
                'result' => $entry['result'],
                'booking_group' => $group === null ? null : self::group($group),
            ];
        }

        return [
            'id' => (int) $series->id,
            'mode' => $series->mode,
            'lock_version' => (int) $series->lock_version,
            'occurrences' => $occurrences,
        ];
    }

    private static function time(?DateTimeInterface $time): ?string
    {
        return $time === null ? null : Carbon::instance($time)->utc()->toIso8601String();
    }
}
