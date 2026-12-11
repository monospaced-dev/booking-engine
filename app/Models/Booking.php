<?php

namespace App\Models;

use App\Models\Concerns\HasDuringRange;
use App\Models\Concerns\SerializesUtcTimestamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Booking extends Model
{
    use HasDuringRange, SerializesUtcTimestamps;

    /**
     * A hold may be extended, but never live longer than this from creation.
     * created_at is stored to the whole second (rounded) while expires_at keeps
     * microseconds, so the cap compares at second precision, like the API.
     */
    public const MAX_HOLD_LIFETIME_SECONDS = 1800;

    protected $fillable = ['resource_id', 'external_type', 'external_id', 'metadata', 'id', 'starts_at', 'ends_at', 'idempotency_key'];

    protected $casts = ['external_id' => 'string', 'lock_version' => 'integer', 'expires_at' => 'datetime', 'cancelled_at' => 'datetime', 'group_id' => 'integer', 'group_position' => 'integer', 'resource_id' => 'integer', 'hold_seconds' => 'integer', 'metadata' => 'array', 'starts_at' => 'datetime', 'ends_at' => 'datetime'];

    protected $hidden = ['during', 'hold_seconds', 'group_position'];

    public function attributesToArray(): array
    {
        $attributes = parent::attributesToArray();
        $attributes['metadata'] = (object) ($this->metadata ?? []);

        return $attributes;
    }

    /** Bookings that currently block time: confirmed, or held and not yet expired. */
    public function scopeActive($query)
    {
        return $query->whereRaw("(status = 'confirmed' OR (status = 'held' AND expires_at > now()))");
    }

    /**
     * Rows an Idempotency-Key still refers to: everything except expired holds,
     * which writers delete and whose keys may be reused. Cancelled bookings stay,
     * so retrying the original POST replays the cancelled booking.
     */
    public function scopeReplayable($query)
    {
        return $query->whereRaw("NOT (status = 'held' AND expires_at <= now())");
    }

    /** Set the public starts_at/ends_at attributes from the stored range. */
    public function withRange(): static
    {
        $parsed = $this->parseDuring($this->during);
        $this->starts_at = $parsed['starts_at'];
        $this->ends_at = $parsed['ends_at'];

        return $this;
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(BookingGroup::class, 'group_id');
    }

    public function resource(): BelongsTo
    {
        return $this->belongsTo(Resource::class);
    }
}
