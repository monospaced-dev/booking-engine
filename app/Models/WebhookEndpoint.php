<?php

namespace App\Models;

use App\Models\Concerns\SerializesUtcTimestamps;
use Illuminate\Database\Eloquent\Model;

/**
 * A URL a tenant registered to receive webhook events. The signing secret is
 * stored encrypted with APP_KEY (the worker needs it back in plain form to sign
 * with) and is returned only once, when the endpoint is created.
 */
class WebhookEndpoint extends Model
{
    use SerializesUtcTimestamps;

    protected $fillable = ['tenant_id', 'url', 'events', 'secret', 'description', 'disabled_at'];

    protected $casts = ['events' => 'array', 'secret' => 'encrypted', 'disabled_at' => 'datetime', 'tenant_id' => 'integer'];

    protected $hidden = ['secret'];

    public static function newSecret(): string
    {
        return 'whsec_'.bin2hex(random_bytes(24));
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'url' => $this->url,
            'events' => $this->events,
            'description' => $this->description,
            'active' => $this->disabled_at === null,
            'created_at' => $this->serializeDate($this->created_at),
            'updated_at' => $this->serializeDate($this->updated_at),
        ];
    }
}
