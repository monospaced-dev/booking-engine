<?php

namespace App\Models;

use App\Models\Concerns\SerializesUtcTimestamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Bookings on several resources that live and die together. The group's status
 * is derived from its members, which always share one status and expiry:
 * held, confirmed or cancelled, or expired once a held group's time runs out.
 */
class BookingGroup extends Model
{
    use SerializesUtcTimestamps;

    protected $fillable = ['tenant_id', 'idempotency_key', 'hold_seconds', 'series_id', 'series_occurrence'];

    protected $casts = ['hold_seconds' => 'integer', 'lock_version' => 'integer', 'series_id' => 'integer', 'series_occurrence' => 'integer'];

    public function members(): HasMany
    {
        return $this->hasMany(Booking::class, 'group_id')->orderBy('group_position');
    }

    /** Expired holds are judged by the database clock, like single holds. */
    public function isExpired(): bool
    {
        return ! $this->members()->exists()
            || $this->members()->where('status', 'held')->whereRaw('expires_at <= now()')->exists();
    }

    public function toApi(): array
    {
        $members = $this->members()->get()->map(fn (Booking $member) => $member->withRange());
        $first = $members->first();
        $status = $this->isExpired() ? 'expired' : $first->status;

        return [
            'id' => $this->id,
            'status' => $status,
            'hold_seconds' => $this->hold_seconds,
            'expires_at' => $first?->expires_at === null ? null : $this->serializeDate($first->expires_at),
            'cancelled_at' => $first?->cancelled_at === null ? null : $this->serializeDate($first->cancelled_at),
            'idempotency_key' => $this->idempotency_key,
            'lock_version' => $this->lock_version,
            'series_id' => $this->series_id,
            'series_occurrence' => $this->series_occurrence,
            'created_at' => $this->serializeDate($this->created_at),
            'updated_at' => $this->serializeDate($this->updated_at),
            'members' => $members->map->toArray()->all(),
        ];
    }
}
