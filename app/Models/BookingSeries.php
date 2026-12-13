<?php

namespace App\Models;

use App\Models\Concerns\SerializesUtcTimestamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Booking groups created together, one per occurrence. The engine never knows
 * the rule behind them; occurrences are numbered in request order from 0.
 * outcome records, per occurrence, whether it was booked or conflicted.
 */
class BookingSeries extends Model
{
    use SerializesUtcTimestamps;

    public const MAX_OCCURRENCES = 52;

    protected $table = 'booking_series';

    protected $fillable = ['tenant_id', 'idempotency_key', 'request_hash', 'mode', 'metadata', 'outcome'];

    protected $casts = ['metadata' => 'array', 'outcome' => 'array', 'lock_version' => 'integer'];

    public function groups(): HasMany
    {
        return $this->hasMany(BookingGroup::class, 'series_id')->orderBy('series_occurrence');
    }

    /**
     * Status is derived from the booked occurrences: cancelled once every one of
     * them is cancelled, otherwise active.
     */
    public function toApi(): array
    {
        $groups = $this->groups()->get()->keyBy('series_occurrence');
        $occurrences = [];
        $live = false;
        foreach ($this->outcome as $entry) {
            $group = $groups->get($entry['occurrence']);
            $api = $group?->toApi();
            if ($api !== null && $api['status'] !== 'cancelled') {
                $live = true;
            }
            $occurrences[] = [
                'occurrence' => $entry['occurrence'],
                'result' => $entry['result'],
                'conflicts' => $entry['conflicts'],
                'booking_group' => $api,
            ];
        }

        return [
            'id' => $this->id,
            'status' => $live ? 'active' : 'cancelled',
            'mode' => $this->mode,
            'metadata' => (object) ($this->metadata ?? []),
            'idempotency_key' => $this->idempotency_key,
            'lock_version' => $this->lock_version,
            'created_at' => $this->serializeDate($this->created_at),
            'updated_at' => $this->serializeDate($this->updated_at),
            'occurrences' => $occurrences,
        ];
    }
}
