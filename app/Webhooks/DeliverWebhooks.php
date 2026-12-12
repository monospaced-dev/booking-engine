<?php

namespace App\Webhooks;

use App\Models\WebhookEndpoint;
use Carbon\Carbon;
use GuzzleHttp\Exception\ResponseException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends due webhook deliveries. Several workers may run at once: each claims
 * rows with SKIP LOCKED, so no delivery is taken by two of them.
 */
class DeliverWebhooks
{
    /** A claimed delivery is retried if its worker dies without reporting back. */
    public const LEASE_SECONDS = 120;

    public function __construct(private UrlGuard $guard) {}

    /** Claim and send up to $batch due deliveries. Returns how many were attempted. */
    public function runOnce(int $batch = 20): int
    {
        $claimed = DB::select('UPDATE webhook_deliveries d
            SET attempts = attempts + 1, last_attempt_at = clock_timestamp(),
                next_attempt_at = clock_timestamp() + (?::integer * interval \'1 second\')
            WHERE d.id IN (
                SELECT d2.id FROM webhook_deliveries d2
                JOIN webhook_endpoints e ON e.id = d2.endpoint_id
                WHERE d2.status = \'pending\' AND d2.next_attempt_at <= clock_timestamp() AND e.disabled_at IS NULL
                ORDER BY d2.next_attempt_at, d2.id
                LIMIT ? FOR UPDATE OF d2 SKIP LOCKED)
            RETURNING d.id, d.event_id, d.endpoint_id, d.attempts', [self::LEASE_SECONDS, $batch]);

        foreach ($claimed as $delivery) {
            $this->deliver($delivery);
        }

        return count($claimed);
    }

    /** Delete events (and their deliveries) older than the retention window. */
    public function prune(): int
    {
        return DB::delete("DELETE FROM webhook_events WHERE created_at < clock_timestamp() - (?::integer * interval '1 day')",
            [config('webhooks.retention_days')]);
    }

    private function deliver(object $delivery): void
    {
        $endpoint = WebhookEndpoint::find($delivery->endpoint_id);
        $event = DB::table('webhook_events')->where('id', $delivery->event_id)->first();
        if ($endpoint === null || $event === null) {
            return; // deleted meanwhile; the cascade removed the delivery too
        }

        $body = json_encode([
            'id' => $event->uuid,
            'type' => $event->type,
            'created_at' => Carbon::parse($event->created_at)->utc()->toIso8601String(),
            'data' => json_decode($event->payload, true),
        ], JSON_UNESCAPED_SLASHES);

        try {
            $target = $this->guard->safeAddress($endpoint->url);
            if (! extension_loaded('curl')) {
                throw new UnsafeWebhookUrl('The curl extension is required to pin the checked address.');
            }
            $timestamp = time();
            $response = Http::withOptions(self::requestOptions($target))->withHeaders([
                'User-Agent' => 'booking-engine-webhooks/1',
                Signature::HEADER => Signature::header($endpoint->secret, $timestamp, $body),
                'Booking-Engine-Event-Id' => $event->uuid,
                'Booking-Engine-Event-Type' => $event->type,
            ])->withBody($body, 'application/json')->post($endpoint->url);

            $this->settle($delivery, $response->status());
        } catch (Throwable $e) {
            // A reply cut off at MAX_REPLY_BYTES still carries its status.
            $status = self::statusFrom($e);
            if ($status !== null) {
                $this->settle($delivery, $status);

                return;
            }
            $this->failed($delivery, null, $e instanceof UnsafeWebhookUrl ? 'Blocked: '.$e->getMessage() : $this->describe($e));
        }
    }

    /** Record the receiver's answer: 2xx delivers, anything else is retried. */
    private function settle(object $delivery, int $status): void
    {
        if ($status >= 200 && $status < 300) {
            DB::update("UPDATE webhook_deliveries SET status = 'delivered', delivered_at = clock_timestamp(),
                next_attempt_at = NULL, last_status_code = ?, last_error = NULL WHERE id = ?", [$status, $delivery->id]);

            return;
        }
        $this->failed($delivery, $status, $status >= 300 && $status < 400
            ? "Got a {$status} redirect; webhooks don't follow redirects." : "Got HTTP {$status}.");
    }

    /** The HTTP status inside a failure, when the receiver did answer. */
    private static function statusFrom(Throwable $e): ?int
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof ResponseException) {
                return $cause->getResponse()->getStatusCode();
            }
            if ($cause instanceof RequestException) {
                return $cause->response->status();
            }
        }

        return null;
    }

    /** Largest reply body read from a receiver; only its status matters. */
    public const MAX_REPLY_BYTES = 65536;

    /**
     * Guzzle options for one send to a checked target. These must keep Guzzle
     * on its curl handler: the 'stream' option, for one, switches it to the
     * stream handler, which can't pin the address and refuses to send. Guzzle
     * also refuses curl's own size and progress options, hence CappedBody.
     *
     * @param  array{host: string, port: int, address: string}  $target
     */
    public static function requestOptions(array $target): array
    {
        $address = str_contains($target['address'], ':') ? '['.$target['address'].']' : $target['address'];

        return [
            'allow_redirects' => false,
            'connect_timeout' => config('webhooks.connect_timeout'),
            'timeout' => config('webhooks.timeout'),
            // Never via a proxy: a proxy would look the name up itself and
            // bypass the pinned address below.
            'proxy' => '',
            // Where the reply goes; stops accepting it past the cap.
            'sink' => new CappedBody(self::MAX_REPLY_BYTES),
            'curl' => [
                // Connect to the address that just passed the check, not to a
                // fresh DNS answer that could now point somewhere private.
                CURLOPT_RESOLVE => ["{$target['host']}:{$target['port']}:{$address}"],
            ],
        ];
    }

    /** Schedule the next attempt, or mark failed once the attempts run out. */
    private function failed(object $delivery, ?int $status, string $error): void
    {
        $delays = config('webhooks.retry_delays');
        $delay = $delays[$delivery->attempts - 1] ?? null;
        DB::update("UPDATE webhook_deliveries SET last_status_code = ?, last_error = ?,
                status = CASE WHEN ?::integer IS NULL THEN 'failed' ELSE 'pending' END,
                next_attempt_at = CASE WHEN ?::integer IS NULL THEN NULL
                    ELSE clock_timestamp() + (?::integer * interval '1 second') END
            WHERE id = ?", [$status, Str::limit($error, 490), $delay, $delay, $delay, $delivery->id]);
    }

    private function describe(Throwable $e): string
    {
        $message = $e->getMessage();
        if (str_contains($message, 'timed out') || str_contains($message, 'Operation timed out')) {
            return 'Timed out waiting for the receiver.';
        }

        return 'Could not connect: '.Str::limit(preg_replace('/\s+/', ' ', $message), 200);
    }
}
