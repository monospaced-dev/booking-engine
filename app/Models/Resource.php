<?php

namespace App\Models;

use App\Exceptions\ResourceInactiveException;
use App\Models\Concerns\SerializesUtcTimestamps;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class Resource extends Model
{
    use HasFactory, SerializesUtcTimestamps;

    protected $fillable = ['tenant_id', 'external_type', 'external_id'];

    protected $casts = ['external_id' => 'string', 'deactivated_at' => 'datetime'];

    public function scopeForTenant(Builder $query, int $tenantId): Builder
    {
        return $query->where('tenant_id', $tenantId);
    }

    /**
     * Call inside the writer's transaction before adding busy time. FOR SHARE
     * conflicts with the UPDATE that deactivates, so a concurrent deactivation
     * either commits first (and this throws) or waits for this write to finish.
     *
     * @throws ResourceInactiveException
     */
    public static function lockActiveForWrite(int $id): void
    {
        $row = DB::selectOne('SELECT deactivated_at FROM resources WHERE id = ? FOR SHARE', [$id]);
        if ($row !== null && $row->deactivated_at !== null) {
            throw new ResourceInactiveException;
        }
    }

    /** Public representation shared by every resource endpoint. */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'external_type' => $this->external_type,
            'external_id' => $this->external_id,
            'active' => $this->deactivated_at === null,
            'deactivated_at' => $this->deactivated_at === null ? null : $this->serializeDate($this->deactivated_at),
        ];
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    public function blackouts(): HasMany
    {
        return $this->hasMany(Blackout::class);
    }
}
