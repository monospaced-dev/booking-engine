<?php

use App\Models\Resource;
use App\Webhooks\CappedBody;
use App\Webhooks\DeliverWebhooks;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    fakeDns();
    $this->resource = Resource::factory()->create();
    $this->withHeaders(apiKeyHeader());
    $this->webhook = registerWebhook(['booking.created', 'booking.cancelled']);
    $this->booking = $this->postJson("/api/resources/{$this->resource->id}/bookings", [
        'starts_at' => '2026-12-18T16:00:00Z', 'ends_at' => '2026-12-18T17:00:00Z',
    ])->assertCreated()->json();
});

function delivery(): object
{
    return DB::table('webhook_deliveries')->orderBy('id')->first();
}

/** Make the next attempt due now, as if its wait had passed. */
function makeDue(): void
{
    DB::update("UPDATE webhook_deliveries SET next_attempt_at = clock_timestamp() - interval '1 second' WHERE status = 'pending'");
}

it('sends a signed event the receiver can verify', function () {
    Http::fake(['hooks.example.com/*' => Http::response('ok', 200)]);

    expect(app(DeliverWebhooks::class)->runOnce())->toBe(1);

    Http::assertSent(function (Request $request) {
        $event = DB::table('webhook_events')->first();
        $body = json_decode($request->body(), true);
        preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $request->header('Booking-Engine-Signature')[0], $sig);
        $expected = hash_hmac('sha256', $sig[1].'.'.$request->body(), $this->webhook['secret']);

        return $request->url() === 'https://hooks.example.com/booking-engine'
            && $request->method() === 'POST'
            && hash_equals($expected, $sig[2])
            && abs((int) $sig[1] - time()) < 60
            && $request->header('Booking-Engine-Event-Id')[0] === $event->uuid
            && $request->header('Booking-Engine-Event-Type')[0] === 'booking.created'
            && $body['id'] === $event->uuid
            && $body['type'] === 'booking.created'
            && $body['data']['booking']['id'] === $this->booking['id'];
    });
    expect(delivery())->status->toBe('delivered')->attempts->toBe(1)->last_status_code->toBe(200)
        ->next_attempt_at->toBeNull()->delivered_at->not->toBeNull();
    expect(app(DeliverWebhooks::class)->runOnce())->toBe(0);
});

it('signs with a different secret per webhook, so a forged signature fails', function () {
    Http::fake(['hooks.example.com/*' => Http::response('', 204)]);
    app(DeliverWebhooks::class)->runOnce();

    Http::assertSent(function (Request $request) {
        preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $request->header('Booking-Engine-Signature')[0], $sig);

        return ! hash_equals(hash_hmac('sha256', $sig[1].'.'.$request->body(), 'whsec_guessed'), $sig[2]);
    });
});

it('retries a failing receiver with growing waits, then gives up', function () {
    Http::fake(['hooks.example.com/*' => Http::response('down', 503)]);
    $deliver = app(DeliverWebhooks::class);

    $deliver->runOnce();
    $first = DB::selectOne("SELECT status, attempts, last_status_code, last_error,
        next_attempt_at BETWEEN clock_timestamp() + interval '55 seconds' AND clock_timestamp() + interval '61 seconds' AS in_a_minute
        FROM webhook_deliveries");
    expect($first)->status->toBe('pending')->attempts->toBe(1)->last_status_code->toBe(503)
        ->last_error->toBe('Got HTTP 503.')->in_a_minute->toBeTrue();
    expect($deliver->runOnce())->toBe(0); // not due yet

    makeDue();
    $deliver->runOnce();
    expect(DB::selectOne("SELECT next_attempt_at BETWEEN clock_timestamp() + interval '295 seconds' AND clock_timestamp() + interval '301 seconds' AS ok
        FROM webhook_deliveries")->ok)->toBeTrue();

    foreach (range(3, 7) as $attempt) {
        makeDue();
        $deliver->runOnce();
    }
    expect(delivery())->status->toBe('failed')->attempts->toBe(7)->next_attempt_at->toBeNull();
    Http::assertSentCount(7);
});

it('recovers on a later attempt', function () {
    Http::fakeSequence('hooks.example.com/*')->push('', 500)->push('', 200);
    $deliver = app(DeliverWebhooks::class);

    $deliver->runOnce();
    makeDue();
    $deliver->runOnce();
    expect(delivery())->status->toBe('delivered')->attempts->toBe(2)->last_error->toBeNull();
});

it('does not follow redirects', function () {
    Http::fake(['hooks.example.com/*' => Http::response('', 302, ['Location' => 'http://10.0.0.1/'])]);
    app(DeliverWebhooks::class)->runOnce();

    expect(delivery())->status->toBe('pending')->last_status_code->toBe(302)
        ->last_error->toBe("Got a 302 redirect; webhooks don't follow redirects.");
    Http::assertSentCount(1);
});

it('records a timeout or a refused connection as a failed attempt', function () {
    Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out after 5001 milliseconds'));
    app(DeliverWebhooks::class)->runOnce();

    expect(delivery())->status->toBe('pending')->attempts->toBe(1)->last_status_code->toBeNull()
        ->last_error->toBe('Timed out waiting for the receiver.');
});

it('checks the address again before sending, in case the name now points inside the network', function () {
    Http::fake();
    fakeDns(['hooks.example.com' => ['10.42.0.15']]);
    app(DeliverWebhooks::class)->runOnce();

    Http::assertNothingSent();
    expect(delivery())->status->toBe('pending')->attempts->toBe(1)
        ->last_error->toBe('Blocked: The hostname resolves to a private or reserved address.');
});

it('holds deliveries for a switched-off webhook until it is switched back on', function () {
    Http::fake(['hooks.example.com/*' => Http::response('', 200)]);
    $this->patchJson("/api/webhooks/{$this->webhook['id']}", ['active' => false])->assertOk();
    expect(app(DeliverWebhooks::class)->runOnce())->toBe(0);

    $this->patchJson("/api/webhooks/{$this->webhook['id']}", ['active' => true])->assertOk();
    expect(app(DeliverWebhooks::class)->runOnce())->toBe(1)->and(delivery()->status)->toBe('delivered');
});

it('shows each attempt in the delivery history', function () {
    Http::fake(['hooks.example.com/*' => Http::response('', 500)]);
    app(DeliverWebhooks::class)->runOnce();

    $this->getJson("/api/webhooks/{$this->webhook['id']}/deliveries")->assertOk()
        ->assertJsonPath('deliveries.0.event_type', 'booking.created')
        ->assertJsonPath('deliveries.0.status', 'pending')
        ->assertJsonPath('deliveries.0.attempts', 1)
        ->assertJsonPath('deliveries.0.last_status_code', 500)
        ->assertOpenApi('/webhooks/{webhook}/deliveries', 'get');
});

it('deletes events past the retention window', function () {
    DB::update("UPDATE webhook_events SET created_at = clock_timestamp() - interval '8 days'");
    $this->deleteJson("/api/resources/{$this->resource->id}/bookings/{$this->booking['id']}")->assertNoContent();

    expect(app(DeliverWebhooks::class)->prune())->toBe(1)
        ->and(array_column(webhookEvents(), 'type'))->toBe(['booking.cancelled'])
        ->and(DB::table('webhook_deliveries')->count())->toBe(1);
});

it('runs one round of the worker from the command line', function () {
    Http::fake(['hooks.example.com/*' => Http::response('', 200)]);

    expect(Artisan::call('webhooks:work', ['--once' => true]))->toBe(0)
        ->and(delivery()->status)->toBe('delivered');
});

it('sends through curl so the checked address stays pinned', function () {
    // Http::fake skips Guzzle's handlers, so this goes through the real one:
    // port 1 on this machine refuses at once. A refused connection proves curl
    // was used; the stream handler would refuse the options before connecting.
    $options = DeliverWebhooks::requestOptions(['host' => 'hooks.example.com', 'port' => 1, 'address' => '127.0.0.1']);

    expect(fn () => (new Client)->post('https://hooks.example.com:1/', $options))
        ->toThrow(ConnectException::class, 'cURL error');
});

it('caps how much of a reply it will read', function () {
    $body = new CappedBody(10);

    expect($body->write('12345'))->toBe(5)
        ->and($body->write('678901'))->toBe(0)
        ->and((string) $body)->toBe('12345');
});

it('counts a 2xx whose long reply was cut off as delivered', function () {
    Http::fake(fn () => throw new ConnectionException('Unable to write to stream', 0, new ResponseException(
        'Unable to write to stream', new GuzzleHttp\Psr7\Request('POST', 'https://hooks.example.com/'), new Response(200))));
    app(DeliverWebhooks::class)->runOnce();

    expect(delivery())->status->toBe('delivered')->last_status_code->toBe(200);
});
