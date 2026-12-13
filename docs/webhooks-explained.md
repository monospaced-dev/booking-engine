# Booking Engine webhooks, explained

*Plain-language guide to how webhooks work in the booking engine. Last updated Dec 12, 2026. The editable copy is a Claude Doc; this is a Markdown export.*

## The big picture

A webhook is the booking engine calling your app when something happens, instead of your app having to keep asking.

Think of a package delivery. Without webhooks, your app is the person who walks to the door every ten minutes to check whether the package came. With webhooks, the courier rings the doorbell. Your app gives the engine a "doorbell": a web address (URL) it can send a message to. When a booking is created, changed, cancelled, or a hold runs out, the engine sends a short message to that address.

Three things have to be true for this to be safe and dependable:

- **No message gets lost.** If the engine records a booking change, the message about it must eventually be delivered, even if something crashes in between.
- **Your app can trust the message.** Anyone on the internet can send a request to your URL, so your app needs a way to tell a real message from a fake one.
- **The engine can't be tricked into calling the wrong place.** Whoever sets the doorbell address chooses where your homelab sends requests, so the engine must refuse addresses that point inside your own network.

The rest of this guide covers how each of those is handled.

## The journey of one event

A single cancellation takes five steps to reach your app, and only the first one happens while the customer waits.

1. **Your app cancels a booking.** It calls `DELETE /bookings/{id}` like it always has.
2. **The engine writes two things at once.** In the same database transaction it marks the booking cancelled *and* adds a row to a to-do list of messages (the `webhook_events` and `webhook_deliveries` tables). Your app gets its `204` reply right away. Nothing has been sent yet.
3. **The worker picks up the to-do item.** A second, separate program called the worker (`php artisan webhooks:work`) checks the to-do list every couple of seconds. It finds the new item and claims it, so no other worker sends it too.
4. **The worker sends it.** It builds the message, signs it with your webhook's secret, and `POST`s it to your URL.
5. **Your app answers.** A `2xx` reply within 5 seconds means delivered, and the item is ticked off. Anything else, or no answer, means "try again later".

The message your app receives looks like this:

```json
{
  "id": "7d0c5b9e-3c1a-4f7e-9a51-2b6f0e8c4d21",
  "type": "booking.cancelled",
  "created_at": "2026-12-18T15:02:11+00:00",
  "data": {
    "booking": {
      "id": 7001, "resource_id": 42, "status": "cancelled",
      "starts_at": "2026-12-18T16:00:00+00:00", "ends_at": "2026-12-18T17:00:00+00:00",
      "lock_version": 4
    }
  }
}
```

The booking's metadata is left out on purpose. The message says *what happened*; if your app needs the full booking, it fetches it with its own API key.

These are the events you can subscribe to:

| Event | When it fires |
| --- | --- |
| `booking.created` | A booking or hold is made |
| `booking.confirmed` | A hold is confirmed |
| `booking.rescheduled` | A booking moves to a new time |
| `booking.cancelled` | A booking is cancelled |
| `booking.hold_expired` | A hold ran out without being confirmed |
| `booking_group.*` | The same five, for a booking group, in one message with every member |
| `booking_series.created`, `booking_series.cancelled` | A series was booked, or some of its visits were cancelled together; one message with each affected occurrence's group |

## Why write it down first (the outbox)

The engine writes the message to a to-do list instead of sending it immediately, because that's the only way to never lose one and never send a false one.

Picture a restaurant. The waiter doesn't run to the kitchen shouting the order; they write it on a ticket and pin it to the rail. The cook works through the rail at their own pace. If the cook is busy or steps out, the ticket waits. It doesn't vanish.

Sending directly from inside the booking request goes wrong in two ways:

- **Your app is down or slow.** The cancellation would hang or fail while waiting for your app, even though cancelling has nothing to do with your app being up.
- **The save fails after the message went out.** If the database rolled the cancellation back (say, a conflict), your app would already have been told "cancelled" about a booking that isn't.

With the to-do list (called an **outbox**), the message row is saved in the same transaction as the booking change. Either both are saved or neither is. So a message exists exactly when the change it describes exists, and sending it is a separate job that can wait, retry and survive restarts.

Two more things the worker handles because it runs on its own:

- **Holds expire on time.** Before, an expired hold was only cleaned up when someone next wrote to that resource. The worker now sweeps expired holds every couple of seconds, so `booking.hold_expired` arrives within seconds of the deadline.
- **Old messages are cleared.** Messages and their history are deleted after 7 days.

## Signing: proving the message is real

Every message carries a signature that only the engine and your app can produce, so your app can reject fakes.

Your webhook URL is a public address. Anyone who learns it could send your app a made-up "booking cancelled" message. Signing works like a wax seal that only two parties own the stamp for:

1. When you register a webhook, the engine gives you a **secret**, for example `whsec_3f9a…`. It's shown only once, in that response. Store it like a password, in your app's `.env`.
2. For each message, the engine mixes the secret with the exact message text and the current time and produces a fingerprint (an **HMAC-SHA256**). It sends that fingerprint in a header:

   `Booking-Engine-Signature: t=1797096131,v1=5d41402abc4b2a76…`
3. Your app does the same calculation with its copy of the secret. If its fingerprint matches `v1`, the message is genuine and unchanged. Someone without the secret can't produce a matching fingerprint, and changing even one character of the message changes it completely.

The `t=` time is included so an old, genuine message can't be replayed months later: your app should reject one where `t` is more than about 5 minutes away from now.

The secret is stored in the engine's database **encrypted** with the app's `APP_KEY`. That's different from API keys, which are stored as one-way hashes: the worker needs the secret back in readable form to sign with. One consequence: if `APP_KEY` is ever changed, existing webhooks can't sign anymore and need to be re-created.

## Retries and duplicates

If your app doesn't answer with a `2xx`, the engine tries again 6 more times over about 21 hours, then gives up and marks the message failed.

| Attempt | Waits before it |
| --- | --- |
| 1 | Sent within seconds |
| 2 | 1 minute |
| 3 | 5 minutes |
| 4 | 30 minutes |
| 5 | 2 hours |
| 6 | 6 hours |
| 7 | 12 hours, then failed |

The waits grow on purpose (called **backoff**): if your app is down for maintenance, hammering it every second doesn't help, and spreading attempts out covers longer outages.

What counts as a failure: any status that isn't `2xx`, no answer within 5 seconds, a connection that can't be made, or a redirect (`3xx`). Redirects aren't followed, because a redirect could point somewhere private (see the next section).

**Your app may get the same message twice.** If your app processed a message but its reply got lost (a network blip, or it took longer than 5 seconds), the engine can't tell and sends it again. Every message has an `id` that stays the same on every retry, so the fix is simple: remember the ids you've handled and skip repeats. Being safe to repeat like this is called being **idempotent**, the same idea as the `Idempotency-Key` header you already send.

Messages can also arrive out of order after a retry. Each booking in a message carries its `lock_version`, which only goes up. If your app already has a higher `lock_version` for that booking, the message is stale and can be ignored.

To see what happened, `GET /webhooks/{id}/deliveries` lists the last 50 deliveries with their status, attempt count, last HTTP status and last error.

## SSRF protection: not letting the engine be aimed at your own network

SSRF stands for **server-side request forgery**: tricking a server into making a request on the attacker's behalf, to a place the attacker can't reach themselves. Three separate checks stop it here, so a bug in one doesn't open the door.

### The problem, in plain terms

The worker runs *inside* your homelab. From there it can reach things the internet can't: your router at `192.168.1.1`, the Kubernetes API, Argo CD, the Longhorn UI, other pods on `10.42.x.x`, devices on Tailscale (`100.x.x.x`). Normally that's fine, because the worker only sends to URLs someone registered.

But whoever registers a webhook chooses that URL. If someone got hold of an API key and registered `https://10.43.0.1/...`, the engine would dutifully send messages to your Kubernetes API, from inside your network, every time a booking changed. Your firewall would never see it, because the request comes from a trusted machine on the inside. It's like a receptionist who'll forward a parcel to any internal office number written on the label, no questions asked.

Today you're the only one with API keys, so this is a "build it right from day one" concern, not an emergency.

### The three checks

1. **When a webhook is registered or changed.** The URL must be `https` on port 443, use a name rather than a raw IP address, and not be an internal-looking name (`localhost`, `*.local`, `*.svc.cluster.local`, and similar). The engine then looks the name up (a DNS lookup) and checks **every** address it points to. If any is private, the registration is refused with a `422`.
2. **Again just before every send.** A DNS name can be changed after it was checked: a trick called **DNS rebinding**, where a name points somewhere harmless at registration and somewhere internal later. So the worker looks the name up again, checks again, and then connects to *exactly the address it just checked*, rather than letting the HTTP library look it up a third time. It also refuses to follow redirects, which are another way to bounce a request to a new place.
3. **The network itself (a NetworkPolicy).** The worker's pod is only allowed out to the public internet on port 443. Every private range is excluded at the Kubernetes level. Even if checks 1 and 2 had a bug, the cluster would drop the connection. This is the backstop.

The private ranges blocked are: `10.0.0.0/8` (which includes the cluster's pods and services), `172.16.0.0/12`, `192.168.0.0/16` (home networks), `100.64.0.0/10` (Tailscale), `127.0.0.0/8` (the machine itself), `169.254.0.0/16` (link-local, where cloud servers keep secret metadata), plus a few reserved ranges and the IPv6 equivalents.

### Testing with a receiver on your laptop

These rules would stop a local test receiver like `http://localhost:8000`. For local development only, set `WEBHOOKS_ALLOW_PRIVATE_URLS=true` in your `.env`. It's off by default and must never be set in the cluster.

## What runs on the homelab

One new Deployment runs the worker, one new NetworkPolicy fences it in, and the monthly digest workflow learns about the new file. All three live in homelab-platform under `workloads/booking-engine/`.

### `webhook-worker.yaml`, section by section

- **`metadata` and the sync-wave annotation.** Named `booking-engine-webhooks`, in wave 3 like the app. The migrate Job runs in wave 2, so the webhook tables exist before the worker starts.
- **`replicas: 1`.** One worker is plenty. Running two would be safe, because each claims different to-do items (`SKIP LOCKED` in the database), but it would only add load.
- **`selector` and `labels`.** `app.kubernetes.io/component: webhooks` is the label the NetworkPolicies use to recognise this pod.
- **`automountServiceAccountToken: false`.** The worker never talks to Kubernetes, so it gets no Kubernetes credentials.
- **`terminationGracePeriodSeconds: 30`.** When Argo replaces the pod, Kubernetes sends a stop signal. The worker finishes the message it's sending (at most 5 seconds) and exits cleanly. A PHP extension, `pcntl`, was added to the image so it can hear that signal.
- **`securityContext` (pod and container).** Same lock-down as the app: not root, read-only filesystem, no Linux capabilities, the default seccomp filter. This is what the namespace's "restricted" pod security level requires.
- **`initContainers: prepare-storage`.** Because the filesystem is read-only, Laravel's `storage/` folder is an empty scratch volume. This step creates the folders Laravel expects inside it before the worker starts.
- **`containers: worker`.** The *same image* as the app (pinned by digest, so Kyverno verifies its signature), but the `command` runs `php artisan webhooks:work` instead of php-fpm. It reads the same settings (`booking-engine-env`) and secrets (`booking-engine-secrets`, which hold `APP_KEY` and the database password).
- **`resources`.** Small: 10m CPU and 48Mi memory requested, capped at 128Mi.
- **No Service, no ports, no probes.** Nothing connects *to* the worker. If it crashes, Kubernetes restarts it, and the to-do list is waiting.

### `networkpolicy.yaml`, what changed

- **`app-to-postgres` and `postgres-from-app`.** `webhooks` was added to the list of components allowed to reach Postgres on 5432, in both directions.
- **New `webhooks-to-internet`.** Lets only the worker pod out to `0.0.0.0/0` (everywhere) on TCP 443, with an `except` list of every private range. This is check 3 from the SSRF section. The app pod still has no internet access at all.
- DNS was already allowed for every pod in the namespace by `allow-dns`, so the worker can look names up.

### `.github/workflows/image-digests.yml`

The workflow that bumps image digests now also updates `webhook-worker.yaml`, so the worker always runs the same build as the app.

### Order of deployment

The worker needs the new image, which has the `webhooks:work` command and the `pcntl` extension. So booking-engine merges first and builds; then the homelab-platform change goes in with the worker pinned to that new digest. If the worker went first on the old image, it would crash-loop with "command not found".

## Using it

Register a URL once, verify the signature on every request, and use the test button to check the whole path.

### 1. Register a webhook

```bash
curl -s -X POST https://booking-engine.example/api/webhooks \
  -H "X-Api-Key: $API_KEY" -H "Content-Type: application/json" \
  -d '{"url":"https://salon.example.com/hooks/booking-engine",
       "events":["booking.cancelled","booking.hold_expired"],
       "description":"Salon demo"}'
```

The reply includes `"secret": "whsec_…"`. Copy it into the salon app's `.env` as `BOOKING_ENGINE_WEBHOOK_SECRET`. It won't be shown again; if it's lost, delete the webhook and register a new one.

Other calls: `GET /webhooks` lists them, `PATCH /webhooks/{id}` changes the URL or events or switches it off with `{"active": false}`, and `DELETE /webhooks/{id}` removes it.

### 2. Receive and verify (Laravel)

```php
Route::post('/hooks/booking-engine', function (Request $request) {
    $body = $request->getContent(); // the raw text, exactly as sent
    preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $request->header('Booking-Engine-Signature', ''), $sig);
    if (! $sig || abs(time() - (int) $sig[1]) > 300) {
        abort(400);
    }
    $expected = hash_hmac('sha256', $sig[1].'.'.$body, config('services.booking_engine.webhook_secret'));
    if (! hash_equals($expected, $sig[2])) {
        abort(400); // not from the engine, or altered
    }

    $event = json_decode($body, true);
    if (ProcessedWebhook::where('event_id', $event['id'])->exists()) {
        return response()->noContent(); // a repeat; already handled
    }
    ProcessedWebhook::create(['event_id' => $event['id']]);
    HandleBookingEvent::dispatch($event); // do the real work after replying

    return response()->noContent();
})->withoutMiddleware(VerifyCsrfToken::class);
```

Three details matter. Sign-check the **raw** body, not re-encoded JSON, or the fingerprint won't match. Compare with `hash_equals`, which takes the same time whether the first or last character differs, so an attacker can't guess the fingerprint one character at a time. And reply fast: hand the real work to a queued job so the reply arrives well within 5 seconds.

### 3. Test the whole path

`POST /webhooks/{id}/test` queues a `webhook.test` message to that one webhook. A few seconds later, `GET /webhooks/{id}/deliveries` shows whether it arrived (`delivered`) or why not (`last_status_code`, `last_error`).

To watch the worker on the cluster:

```bash
kubectl -n booking-engine logs deploy/booking-engine-webhooks -f
```

## Glossary

| Term | Meaning here |
| --- | --- |
| Webhook | A URL your app registers so the engine can send it messages when bookings change |
| Event | One thing that happened, such as `booking.cancelled`, with an `id` that never changes |
| Delivery | One event on its way to one webhook, with its attempts and result |
| Outbox | The to-do list of messages, saved in the same transaction as the change it describes |
| Worker | The separate program (`webhooks:work`) that sends deliveries and expires holds |
| Transaction | A group of database writes that are saved all together or not at all |
| HMAC / signature | A fingerprint of the message made with a shared secret; proves who sent it and that it wasn't changed |
| Backoff | Waiting longer between each retry |
| Idempotent | Safe to do twice: the second time changes nothing |
| SSRF | Server-side request forgery: tricking a server into calling somewhere it shouldn't, usually inside its own network |
| DNS rebinding | Re-pointing a name to a different address after it was checked |
| Private range | IP addresses that only exist inside a network, such as `192.168.x.x` or `10.x.x.x` |
| NetworkPolicy | A Kubernetes rule saying which connections a pod may make or receive |
| `SKIP LOCKED` | A Postgres option that lets two workers each grab different rows instead of waiting on each other |
