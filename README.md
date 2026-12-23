# booking-engine

[![build-scan-sign](https://github.com/monospaced-dev/booking-engine/actions/workflows/build-sign.yml/badge.svg)](https://github.com/monospaced-dev/booking-engine/actions/workflows/build-sign.yml)

A small, schema-agnostic booking API built with Laravel 13 and PostgreSQL. It
answers one question for other services: **when is this resource busy?**, and
it guarantees that two bookings for the same resource can never overlap.

It was built as the scheduling backend for Inspector Service (a home-inspection
app), but it knows nothing about inspections. Callers register their own
things as *resources* (`external_type` + `external_id`), book time against
them, and ask for merged busy ranges. Turning busy time into free slots,
business hours or anything else domain-specific stays in the caller.

**Guides:** [API guide](docs/api-guide.md) (how another app uses the engine, with a worked
checkout example) · [Webhooks, explained](docs/webhooks-explained.md) (the outbox, the
worker, signing, retries and SSRF protection, in plain language) ·
[OpenAPI spec](docs/openapi.yaml) (the contract).

## Design highlights

- **Overlaps are impossible at the database level.** Each booking stores its
  time as a `tstzrange`, and a GiST exclusion constraint
  (`EXCLUDE USING gist (resource_id WITH =, during WITH &&)`, via
  `btree_gist`) rejects any overlapping booking for the same resource. There
  is no check-then-insert race; a conflict surfaces as `409 Conflict`.
- **Cancelled bookings are kept, not deleted.** `DELETE` marks a booking
  `cancelled`; the exclusion constraint is partial (`WHERE status <> 'cancelled'`),
  so the slot frees up immediately while the row stays readable.
- **Blackouts can be enforced per request.** Bookings may overlap blackouts by default;
  `reject_blackouts: true` refuses them with `409 blackout_conflict`, checked in the
  same transaction as the write.
- **Deactivated resources keep their history.** A deactivated resource still
  answers every read but refuses new busy time with `409 resource_inactive`.
  Writers take a `FOR SHARE` lock on the resource row, so deactivation can't race
  an in-flight booking.
- **Idempotent booking creation.** `POST .../bookings` accepts an
  `Idempotency-Key` header, backed by a partial unique index on
  `(resource_id, idempotency_key)`. A retry returns the original booking with
  `200`, including when two identical requests race each other.
- **Busy-time oracle.** `GET .../busy` merges booking and blackout instant ranges
  into one sorted list of non-overlapping ranges in UTC. Consumers calculate
  local-day and DST boundaries and send explicit offsets; resources have no timezone.
- **API-key auth, stored hashed.** Keys are 64-char random strings; only their
  SHA-256 hash is stored. Keys can be deactivated and reactivated without
  deleting them.
- **Honest health check.** `GET /api/health` actually opens a database
  connection and returns `503` if it can't, without leaking connection details.

## API

All routes are under `/api`. Everything except `health` and `ping` requires an
`X-Api-Key` header.

| Method | Path | Purpose |
| --- | --- | --- |
| `GET` | `/health` | DB connectivity check (no auth) |
| `GET` | `/ping` | Liveness, `204` (no auth) |
| `POST` | `/resources` | Register a resource (`external_type`, `external_id` as an integer or a string such as a UUID); idempotent on the external pair |
| `GET` | `/resources/{resource}` | Get a resource, including `active` |
| `PATCH` | `/resources/{resource}` | Deactivate (`{"active": false}`) or reactivate a resource |
| `GET` | `/resources/{resource}/busy?from=&to=` | Merged busy ranges in a window |
| `POST` | `/busy` | Merged busy ranges for several resources in one call |
| `GET` | `/resources/{resource}/bookings?from=&to=` | List bookings in a required window of at most 366 days; `include_cancelled=true` adds cancelled ones |
| `POST` | `/resources/{resource}/bookings` | Create a booking (`starts_at`, `ends_at`, optional `metadata`), or hold the time with `hold_seconds`; `409` on overlap |
| `GET` | `/resources/{resource}/bookings/{booking}` | Get a booking; the `ETag` is its version |
| `PATCH` | `/resources/{resource}/bookings/{booking}` | Reschedule a booking (`If-Match` required); `409` on overlap |
| `POST` | `/resources/{resource}/bookings/{booking}/confirm` | Confirm a held booking |
| `POST` | `/resources/{resource}/bookings/{booking}/extend` | Extend a hold (`If-Match`, `extend_seconds` 60–900, 30-minute total cap) |
| `DELETE` | `/resources/{resource}/bookings/{booking}` | Cancel a booking (soft: stays readable, stops blocking time) |
| `GET` | `/bookings/lookup` | Find bookings by your own reference: an idempotency key (single or group) or a metadata key/value |
| `POST` | `/bookings/search` | Bookings for up to 100 resources in one window, grouped by resource |
| `POST` | `/booking-groups` | Book several resources at once (stylist + chair, back-to-back services); all or nothing, optional hold |
| `GET` | `/booking-groups/{group}` | Get a group and its member bookings |
| `PATCH` | `/booking-groups/{group}` | Move every member atomically (`If-Match` required) |
| `POST` | `/booking-groups/{group}/confirm` | Confirm a held group |
| `POST` | `/booking-groups/{group}/extend` | Extend a held group |
| `DELETE` | `/booking-groups/{group}` | Cancel every member |
| `POST` | `/booking-series` | Book repeat visits (standing appointments): the client sends explicit occurrences, each booked as a confirmed group; partial or all-or-nothing |
| `GET` | `/booking-series/{series}` | Get a series and its occurrences |
| `DELETE` | `/booking-series/{series}` | Cancel occurrences from a point on, or every upcoming one |
| `GET` | `/resources/{resource}/blackouts?from=&to=` | List blackouts in a required window of at most 366 days |
| `POST` | `/resources/{resource}/blackouts` | Add a blackout (`starts_at`, `ends_at` with explicit offsets, optional `note` up to 255 characters, optional `Idempotency-Key`); at most 366 days |
| `POST` | `/blackouts/bulk` | Up to 500 blackouts across resources in one call, all or nothing; re-sending existing keys is safe |
| `DELETE` | `/resources/{resource}/blackouts/{blackout}` | Remove a blackout |
| `GET` | `/webhooks` | List your webhooks |
| `POST` | `/webhooks` | Register a URL for booking events (`url`, `events`); the signing secret is returned only here |
| `GET` | `/webhooks/{webhook}` | Get one webhook |
| `PATCH` | `/webhooks/{webhook}` | Change `url`, `events`, `description`, or switch it off and on with `active` |
| `DELETE` | `/webhooks/{webhook}` | Remove a webhook and its delivery history |
| `POST` | `/webhooks/{webhook}/test` | Send a `webhook.test` event to that webhook |
| `GET` | `/webhooks/{webhook}/deliveries` | The 50 latest deliveries, for troubleshooting |

Example:

```bash
curl -s -X POST http://localhost:8080/api/resources/1/bookings \
  -H "X-Api-Key: $API_KEY" \
  -H "Idempotency-Key: appointment-42" \
  -H "Content-Type: application/json" \
  -d '{"starts_at":"2026-10-01T14:00:00-05:00","ends_at":"2026-10-01T16:00:00-05:00"}'
```

### Tenants

Each API key belongs to one tenant and can only access that tenant's resources,
bookings, blackouts, busy ranges and holds. Foreign IDs return 404 `not_found`,
just like missing IDs; batch busy returns 422 `validation_failed` and names foreign
IDs as unknown in `errors.resource_ids`. Resource external pairs are unique per
tenant, so two businesses can each register `stylist` / `1`. Response shapes and
request headers stay the same; the key chooses the tenant, never client input.
Idempotency keys remain resource-scoped, and holds on separate tenants' resources
can overlap independently.

The Phase 11 migration creates `default` and assigns all existing keys (including
inactive keys) and resources to it. Current clients retain their keys and IDs.
New keys require an existing tenant name:

```sh
php artisan tenant:create salon-two
php artisan apikey:generate --name=salon-two-service --tenant=salon-two
php artisan apikey:deactivate --name=salon-two-service --tenant=salon-two
php artisan apikey:reactivate --name=salon-two-service --tenant=salon-two
```

Tenant names are unique. `tenant:create` rejects an existing name; key generation
fails without `--tenant`, for an unknown tenant, or when that tenant already has a
key with the same name. Key names are unique per tenant (enforced in the database),
so two tenants can each have a key called `service`; lifecycle commands therefore
require both `--name` and `--tenant`.

Deploy with API writes paused: migrate and deploy the tenant-aware code together,
then resume traffic. Older writers omit the newly required tenant columns.
Rollback fails atomically if tenants have created duplicate external pairs;
resolve those identities before rolling back. There are no cross-tenant admin
endpoints or PostgreSQL row-level security. Rate limits and metrics retain their
existing behavior.

### API keys

```bash
php artisan apikey:generate --name=inspector-service --tenant=default    # prints the key once
php artisan apikey:deactivate --name=inspector-service --tenant=default
php artisan apikey:reactivate --name=inspector-service --tenant=default
```

## Running locally

With Docker (Postgres, php-fpm and nginx, same images as production):

```bash
docker compose up --build
docker compose exec fpm php artisan migrate
docker compose exec fpm php artisan apikey:generate --name=local --tenant=default
curl http://localhost:8080/api/health
```

Postgres is published on host port `5433` so it doesn't clash with a local
install. The compose file's credentials and `APP_KEY` are for local use only.

### Tests

The suite uses Pest and runs against PostgreSQL. The exclusion constraint and
`tstzrange` columns don't exist in SQLite. `.env.testing` expects a
`booking_engine_test` database on `127.0.0.1:5432`.

```bash
composer install
composer test
```

## Container images and supply chain

Production runs as two containers in one pod: **php-fpm** (`docker/Dockerfile.fpm`)
and **nginx** (`docker/Dockerfile.nginx`), talking over the pod's loopback.
Both are built for `linux/arm64` and run as non-root numeric users (`33` and
`101`), so they pass the Kubernetes *restricted* Pod Security profile.

[`build-scan-sign`](.github/workflows/build-sign.yml) runs on every push to
`main`:

1. Builds each image natively on an arm64 runner.
2. Scans it with **Trivy** and fails on any fixable HIGH or CRITICAL
   vulnerability, before anything is published.
3. Pushes to GHCR: `ghcr.io/monospaced-dev/booking-engine-fpm` and
   `ghcr.io/monospaced-dev/booking-engine-nginx`.
4. Signs each image by digest with **cosign** keyless signing (GitHub OIDC,
   recorded in Sigstore's Rekor transparency log).

Pull requests are built and scanned but never pushed or signed. Every
third-party action is pinned to a full commit SHA, not a tag.

Verify an image yourself:

```bash
cosign verify ghcr.io/monospaced-dev/booking-engine-fpm@sha256:<digest> \
  --certificate-identity-regexp '^https://github.com/monospaced-dev/booking-engine/\.github/workflows/build-sign\.yml@refs/heads/main$' \
  --certificate-oidc-issuer https://token.actions.githubusercontent.com
```

## Deployment

It runs on a self-hosted arm64 k3s cluster, managed by Argo CD from
[homelab-platform](https://github.com/monospaced-dev/homelab-platform).
Images are deployed by digest. Kyverno admits only images signed by this
workflow, and the namespace is locked down with default-deny NetworkPolicies.

### Webhooks

Booking changes are pushed to registered URLs as signed JSON events
(`booking.created`, `.confirmed`, `.rescheduled`, `.cancelled`, `.hold_expired`,
and the same five for `booking_group`). Each change writes its event in the same
transaction (an outbox), and a separate worker, `php artisan webhooks:work`, sends
them with retries over about 21 hours. The worker also expires lapsed holds on
time, so `hold_expired` arrives without waiting for the next write. Webhook URLs
must be public https hostnames; private and cluster addresses are refused when
saved and again before each send (SSRF protection), and the worker pod's egress
NetworkPolicy blocks private ranges as a backstop. For local development,
`WEBHOOKS_ALLOW_PRIVATE_URLS=true` allows `http://localhost` receivers.

## Operability

Authenticated `/api` routes share a per-API-key budget across routes: by default
600 requests per minute, set by `API_RATE_LIMIT_PER_MINUTE`. Excess requests return
429 `too_many_requests` with `Retry-After` in seconds. `/api/health` and `/api/ping`
are exempt. Key usage timestamps update only when null or strictly older than
60 seconds, via one conditional UPDATE.

The configured cache store is used for throttling. `config/cache.php` defaults to
`database`, `.env.example` specifies `CACHE_STORE=database`, and the production-mode
Compose service does not override it. Limits are shared across pods using the
same database/cache table and cache prefix. External production environment
configuration is outside this repository; verify it has no `CACHE_STORE` override.
A `file` or `array` override makes limits local to the pod or process respectively.

Prometheus should scrape **HTTP port 8080, path `/metrics`** on each nginx/FPM pod,
with `Authorization: Bearer <METRICS_TOKEN>`. Port 9000 speaks FastCGI, not HTTP.
Set `METRICS_TOKEN` to a nonempty secret; its default is unset (endpoint returns
404). Missing or wrong bearer credentials return 401; API keys do not grant access.
The token comparison uses `hash_equals`. No Kubernetes manifests are changed.

`promphp/prometheus_client_php` provides Prometheus text format:

- `booking_engine_http_requests_total`: request counter.
- `booking_engine_http_request_duration_seconds`: histogram in seconds, using the
  client's default buckets.

Both use `method`, `route` and `status` labels. Routes include their URI template
(e.g. `/api/resources/{resource}/busy`); unknown routes use `unmatched`.
Recording failures are caught and logged at warning level without changing the
API response. Final rendered errors are counted; `/metrics` requests are excluded
regardless of status.
Latency runs from entry into global middleware through rendering the response,
excluding network transmission. APCu storage in the FPM image shares metrics among
workers in one pod; counters reset on restart or APCu eviction and are **not shared
across pods**. Scrape every pod and aggregate in Prometheus.
`METRICS_STORAGE` selects `apcu` (default) or `memory`. Tests explicitly select
`memory`. If APCu is missing or disabled, `apcu` falls back to in-memory storage;
in-memory metrics last only for the current application process/request and do
not persist across separate FPM requests. `/metrics` is operational and excluded
from the API OpenAPI spec.
