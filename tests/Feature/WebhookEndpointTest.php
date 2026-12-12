<?php

use App\Models\Tenant;
use App\Models\WebhookEndpoint;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    fakeDns([
        'hooks.example.com' => ['93.184.216.34'],
        'dual.example.com' => ['93.184.216.34', '2606:2800:220:1::1'],
        'internal.example.com' => ['192.168.1.10'],
        'mixed.example.com' => ['93.184.216.34', '10.43.0.10'],
        'tailnet.example.com' => ['100.101.102.103'],
        'metadata.example.com' => ['169.254.169.254'],
        'localhost' => ['127.0.0.1'],
    ]);
    $this->headers = apiKeyHeader();
    $this->withHeaders($this->headers);
});

it('registers a webhook and shows the signing secret only once', function () {
    $created = $this->postJson('/api/webhooks', [
        'url' => 'https://hooks.example.com/booking-engine',
        'events' => ['booking.created', 'booking.cancelled'],
        'description' => 'Salon app',
    ])->assertCreated()->assertJsonPath('active', true)->assertJsonPath('events', ['booking.created', 'booking.cancelled'])
        ->assertOpenApi('/webhooks', 'post');
    expect($created->json('secret'))->toMatch('/^whsec_[0-9a-f]{48}$/');

    $id = $created->json('id');
    $this->getJson("/api/webhooks/{$id}")->assertOk()->assertJsonMissingPath('secret')
        ->assertJsonPath('description', 'Salon app')->assertOpenApi('/webhooks/{webhook}', 'get');
    $this->getJson('/api/webhooks')->assertOk()->assertJsonCount(1, 'webhooks')->assertJsonMissingPath('webhooks.0.secret')
        ->assertOpenApi('/webhooks', 'get');

    // Stored encrypted, readable by the worker.
    $raw = DB::table('webhook_endpoints')->where('id', $id)->value('secret');
    expect($raw)->not->toBe($created->json('secret'))
        ->and(WebhookEndpoint::find($id)->secret)->toBe($created->json('secret'));
});

it('accepts a hostname whose addresses are all public, IPv4 and IPv6', function () {
    registerWebhook(['booking.created'], 'https://dual.example.com/hooks?source=be');
});

it('rejects webhook URLs that could reach a private network', function (string $url, string $reason) {
    $this->postJson('/api/webhooks', ['url' => $url, 'events' => ['booking.created']])
        ->assertUnprocessable()->assertJsonPath('errors.url.0', $reason)->assertOpenApi('/webhooks', 'post');
    expect(WebhookEndpoint::count())->toBe(0);
})->with([
    'plain http' => ['http://hooks.example.com/x', 'The URL must use https on the standard port (443).'],
    'other port' => ['https://hooks.example.com:8443/x', 'The URL must use https on the standard port (443).'],
    'IP address' => ['https://10.43.0.1/x', 'Use a hostname, not an IP address.'],
    'public IP address' => ['https://93.184.216.34/x', 'Use a hostname, not an IP address.'],
    'IPv6 address' => ['https://[::1]/x', 'Use a hostname, not an IP address.'],
    'cluster service name' => ['https://booking-engine.booking-engine.svc.cluster.local/x', 'The URL points to a private network name.'],
    'localhost' => ['https://localhost/x', 'The URL points to a private network name.'],
    'home LAN address' => ['https://internal.example.com/x', 'The hostname resolves to a private or reserved address.'],
    'one private address among public ones' => ['https://mixed.example.com/x', 'The hostname resolves to a private or reserved address.'],
    'tailnet address' => ['https://tailnet.example.com/x', 'The hostname resolves to a private or reserved address.'],
    'cloud metadata address' => ['https://metadata.example.com/x', 'The hostname resolves to a private or reserved address.'],
    'unresolvable name' => ['https://nowhere.example.com/x', 'The hostname does not resolve to an address.'],
    'credentials in URL' => ['https://user:pw@hooks.example.com/x', 'The URL may not contain a username or password.'],
    'not http' => ['ftp://hooks.example.com/x', 'The URL must be a full https:// address.'],
    'not a URL' => ['hooks.example.com', 'The URL must be a full https:// address.'],
]);

it('allows private URLs only when local development turns that on', function () {
    $this->postJson('/api/webhooks', ['url' => 'http://localhost:8000/hooks', 'events' => ['booking.created']])->assertUnprocessable();

    config(['webhooks.allow_private_urls' => true]);
    registerWebhook(['booking.created'], 'http://localhost:8000/hooks');
});

it('validates the subscribed events', function (mixed $events) {
    $this->postJson('/api/webhooks', ['url' => 'https://hooks.example.com/x', 'events' => $events])
        ->assertUnprocessable()->assertOpenApi('/webhooks', 'post');
})->with([
    'missing' => [null],
    'empty' => [[]],
    'unknown' => [['booking.deleted']],
    'test event' => [['webhook.test']],
    'duplicated' => [['booking.created', 'booking.created']],
    'not a list' => [['a' => 'booking.created']],
]);

it('updates the URL, events and description, and switches a webhook off and on', function () {
    $id = registerWebhook(['booking.created'])['id'];

    $this->patchJson("/api/webhooks/{$id}", ['events' => ['booking.cancelled'], 'description' => 'Front desk', 'url' => 'https://dual.example.com/x'])
        ->assertOk()->assertJsonPath('events', ['booking.cancelled'])->assertJsonPath('url', 'https://dual.example.com/x')
        ->assertOpenApi('/webhooks/{webhook}', 'patch');
    $this->patchJson("/api/webhooks/{$id}", ['active' => false])->assertOk()->assertJsonPath('active', false);
    $this->patchJson("/api/webhooks/{$id}", ['active' => true])->assertOk()->assertJsonPath('active', true);
    $this->patchJson("/api/webhooks/{$id}", ['url' => 'https://internal.example.com/x'])->assertUnprocessable()
        ->assertOpenApi('/webhooks/{webhook}', 'patch');
    $this->patchJson("/api/webhooks/{$id}", ['events' => []])->assertUnprocessable();
    expect(WebhookEndpoint::find($id)->url)->toBe('https://dual.example.com/x');
});

it('deletes a webhook with its delivery history', function () {
    $id = registerWebhook(['booking.created'])['id'];
    $this->postJson("/api/webhooks/{$id}/test")->assertAccepted();

    $this->deleteJson("/api/webhooks/{$id}")->assertNoContent()->assertOpenApi('/webhooks/{webhook}', 'delete');
    $this->getJson("/api/webhooks/{$id}")->assertNotFound();
    expect(DB::table('webhook_deliveries')->count())->toBe(0);
});

it('limits each tenant to ten webhooks', function () {
    foreach (range(1, 10) as $i) {
        registerWebhook(['booking.created'], "https://hooks.example.com/{$i}");
    }
    $this->postJson('/api/webhooks', ['url' => 'https://hooks.example.com/11', 'events' => ['booking.created']])
        ->assertUnprocessable()->assertJsonValidationErrors('url');

    // Another tenant has its own ten.
    $other = apiKeyHeader(Tenant::create(['name' => 'other'])->id);
    registerWebhook(['booking.created'], 'https://hooks.example.com/1', $other);
});

it('queues a test event to one webhook and lists its deliveries', function () {
    $id = registerWebhook(['booking.created'])['id'];
    $otherId = registerWebhook(['booking.created'], 'https://dual.example.com/x')['id'];

    $eventId = $this->postJson("/api/webhooks/{$id}/test")->assertAccepted()->assertOpenApi('/webhooks/{webhook}/test', 'post')
        ->json('event_id');
    expect($eventId)->toMatch('/^[0-9a-f-]{36}$/');

    $this->getJson("/api/webhooks/{$id}/deliveries")->assertOk()
        ->assertJsonCount(1, 'deliveries')
        ->assertJsonPath('deliveries.0.event_id', $eventId)
        ->assertJsonPath('deliveries.0.event_type', 'webhook.test')
        ->assertJsonPath('deliveries.0.status', 'pending')
        ->assertJsonPath('deliveries.0.attempts', 0)
        ->assertOpenApi('/webhooks/{webhook}/deliveries', 'get');
    $this->getJson("/api/webhooks/{$otherId}/deliveries")->assertOk()->assertJsonCount(0, 'deliveries');
    expect(webhookEvents()[0]['data'])->toBe(['webhook_id' => $id]);
});

it('refuses a test event for a switched-off webhook', function () {
    $id = registerWebhook(['booking.created'])['id'];
    $this->patchJson("/api/webhooks/{$id}", ['active' => false])->assertOk();

    $this->postJson("/api/webhooks/{$id}/test")->assertConflict()->assertJsonPath('code', 'webhook_disabled')
        ->assertOpenApi('/webhooks/{webhook}/test', 'post');
});

it("keeps each tenant's webhooks private", function () {
    $id = registerWebhook(['booking.created'])['id'];
    $this->withHeaders(apiKeyHeader(Tenant::create(['name' => 'other'])->id));

    $this->getJson('/api/webhooks')->assertOk()->assertJsonCount(0, 'webhooks');
    $this->getJson("/api/webhooks/{$id}")->assertNotFound();
    $this->patchJson("/api/webhooks/{$id}", ['active' => false])->assertNotFound();
    $this->postJson("/api/webhooks/{$id}/test")->assertNotFound();
    $this->getJson("/api/webhooks/{$id}/deliveries")->assertNotFound();
    $this->deleteJson("/api/webhooks/{$id}")->assertNotFound();
    expect(WebhookEndpoint::find($id)->disabled_at)->toBeNull();
});
