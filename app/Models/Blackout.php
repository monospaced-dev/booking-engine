<?php

namespace App\Models;

use App\Exceptions\BlackoutConflictException;
use App\Models\Concerns\HasDuringRange;
use App\Models\Concerns\SerializesUtcTimestamps;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Blackout extends Model
{
    use HasDuringRange, HasFactory, SerializesUtcTimestamps;

    protected $fillable = ['resource_id', 'during', 'note', 'idempotency_key'];

    protected $hidden = ['during'];

    public function attributesToArray(): array
    {
        $attributes = parent::attributesToArray();
        foreach ($this->parseDuring($this->during) as $key => $date) {
            $attributes[$key] = $this->serializeDate($date);
        }

        return $attributes;
    }

    /**
     * Refuse a write whose time overlaps a blackout. Call inside the writer's
     * transaction, after its row is in, so booking overlaps and idempotent
     * retries are settled first. A blackout committed after this check counts
     * as added after the booking, which is always allowed.
     *
     * @throws BlackoutConflictException
     */
    public static function assertNone(int $resourceId, CarbonInterface $startsAt, CarbonInterface $endsAt): void
    {
        if (self::where('resource_id', $resourceId)->overlapping($startsAt, $endsAt)->exists()) {
            throw new BlackoutConflictException;
        }
    }

    public function resource(): BelongsTo
    {
        return $this->belongsTo(Resource::class);
    }
}
