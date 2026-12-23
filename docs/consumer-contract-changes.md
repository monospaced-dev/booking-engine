# Consumer contract changes

## Phase 3

Implemented on `fix/phase-3-contract`; contract source: [openapi.yaml](openapi.yaml).
Update BookingEngineClient before bringing the offline consumer back online.
Timestamp replacements and status changes below are intentional.

| Endpoint | Before | After |
|---|---|---|
| All API error responses | No machine-readable code; most had only `message` | Always `message` and `code`. Existing fields remain, including validation `errors` and framework debug fields. |
| Protected operations, 401 | `message: Unauthorized` | Same message, plus `code: unauthorized` |
| POST `/api/resources/{resource}/bookings`, 409 | Only `error` | Retains `error`; adds identical `message` and `code: booking_conflict` |
| All validated operations, 422 | Laravel `message` and field `errors` | Same fields, plus `code: validation_failed` |
| DELETE `/api/resources/{resource}/bookings/{booking}` and `/blackout-dates/{blackoutDate}`, wrong parent | 403, `message: Forbidden` | 404, `message: Resource not found.`, `code: not_found`; record retained |
| Resource-bound operations, missing resource or child | 404, `message: Resource not found.` | Same status/message, plus `code: not_found` |
| Unknown `/api/*` route | 404, `message: Resource not found.` | 404, `message: Route not found.`, `code: route_not_found` |
| Framework API errors | Framework payload without code | Retains payload, adds message when absent and status-based code: `unauthorized` (401), `forbidden` (403), `method_not_allowed` (405), `validation_failed` (422), `too_many_requests` (429), `internal_error` (other 5xx), `request_failed` (other errors) |
| GET `/api/health`, 503 | `status: error`, `database: unreachable` | Retains both; adds `message: Database unavailable.`, `code: database_unavailable` |
| POST `/api/resources/{resource}/bookings`, 201 | No `created_at` or `updated_at` | Adds both stored timestamps; same full fields and values as GET and 200 replay |
| POST and GET `/api/resources/{resource}/bookings` (including 200 replay) | `starts_at`/`ends_at`, and existing audit timestamps, used fractional `Z` format, e.g. `2026-07-21T15:00:00.000000Z` | All four timestamps use UTC seconds, e.g. `2026-07-21T15:00:00+00:00` |
| POST and GET `/api/resources/{resource}/blackout-dates` | `created_at`/`updated_at` used fractional `Z` format | Both use UTC seconds with `+00:00` |
| POST `/api/resources/{resource}/blackout-dates`, 201 | Optional keys absent if omitted; supplied times returned as `HH:MM` | Always includes `start_time`, `end_time`, `note` (null if absent). Times use stored `HH:MM:SS`; full object matches GET |
| POST `/api/resources` | 200 for both creation and lookup | 201 on creation, 200 for an existing resource; retains the full existing payload and `created` boolean |

`/busy` already uses the agreed timestamp format. No changes to datetime input
validation from Phase 2, metadata storage/shape, idempotency behavior, timezone
conflicts, interval storage, deletion success (204), or resource update fields.
The OpenAPI document covers the service routes, including health and ping;
the unused `/api/user` scaffold and web `/up` route remain outside the spec.

Validation: all behavior changes first reproduced by failing tests, then fixed.
The validator's Composer dry run resolved 11 new dev dependencies with no
updates or removals of existing packages. Real HTTP response schema checks and
negative mutation checks run in the existing Postgres-backed Pest suite.


## Phase 4: idempotency hardening

Implemented on `fix/phase-4-idempotency` (B5, B6, B7). All rows below apply to
POST `/api/resources/{resource}/bookings`; the header remains optional.

| Endpoint | Before | After |
|---|---|---|
| POST `/api/resources/{resource}/bookings`, invalid `Idempotency-Key` | Arbitrary keys accepted; oversized values could return 500; empty and `0` skipped replay lookup | A supplied header must match `^[A-Za-z0-9_-]{1,128}$`. Invalid values return 422 `validation_failed` with `errors.Idempotency-Key`. `0` replays correctly. |
| POST `/api/resources/{resource}/bookings`, reused key with changed payload | 200 with the original booking, silently ignoring changes | 422 `idempotency_mismatch` with `message` and `code`; original booking retained. |
| POST `/api/resources/{resource}/bookings`, matching concurrent retry | Exclusion violation could return a spurious 409 | Re-select by `(resource_id, idempotency_key)` after 23P01 or 23505; matching payload returns 200 with the same full stored booking as other replays. |
| POST `/api/resources/{resource}/bookings`, different concurrent payload | 409 on exclusion violation, or unchecked replay on unique violation | A found key with differing payload returns 422 `idempotency_mismatch` through the shared replay path. An exclusion violation with no row for the requested key remains 409 `booking_conflict`. |

Comparison uses UTC instants at the existing INSERT's second precision and the
existing validated metadata (only `appointment_id` is retained). Equivalent
explicit offsets match. Omitted metadata and an empty array match the existing
empty stored payload. Unknown metadata fields retain their existing behavior;
this phase does not implement B8. Keys remain resource-scoped. No fingerprint,
migration, endpoint or booking storage change was added. The OpenAPI header
constraint and both booking 422 envelopes are documented and checked against
real responses.

Concurrency coverage lives outside `RefreshDatabase` in `tests/Integration`.
Each case runs with `DatabaseMigrations` and starts a separate PHP process with
its own Postgres connection. The winning INSERT stays uncommitted until
`pg_blocking_pids` proves the HTTP retry is blocked on it, then commits. A thin
connection subclass records and rethrows real query exceptions; no exception is
mocked. Cases cover matching replay, changed start/end/metadata, missing key,
unkeyed winner and a disjoint-range 23505 mismatch. Processes, connections and
committed fixtures are cleaned up in `finally`; migrations reset each case.

Validation: full suite passed on PostgreSQL 17.11 with `--fail-on-risky`: 149
tests, 672 assertions. B7, B5 and B6 each had failing regression tests confirmed
before implementation and are committed separately. Pint and diff checks pass.


## Phase 5: atomic reschedule and booking versions

Implemented on `feat/phase-5-reschedule`; contract source: [openapi.yaml](openapi.yaml).

| Endpoint / header | Consumer contract |
|---|---|
| GET `/api/resources/{resource}/bookings/{booking}` | 200 full booking, same object shape as list; quoted `ETag` matches `lock_version`. Wrong parent or missing resource/booking: 404 `not_found`. |
| PATCH `/api/resources/{resource}/bookings/{booking}` | Requires `starts_at` and `ends_at`, using POST validation: explicit offsets, end after start. Changes times only; resource and metadata input are ignored. Success: 200 full booking with incremented version and matching quoted `ETag`. |
| Booking objects in POST, GET one, PATCH and list | Add integer `lock_version`, initially 1. POST creation and replay, GET one and PATCH include strong quoted `ETag`, e.g. `"1"`. List has versions on objects and no booking ETag header. |
| PATCH `If-Match` | Send exactly one strong quoted version from the latest booking ETag, e.g. `"1"`. Missing: 428 `precondition_required`. Stale, malformed, weak, wildcard or list: 412 `precondition_failed`. |
| PATCH overlap | 409 `booking_conflict`, same `error`/`message`/`code` envelope as POST. Previous times, updated_at and lock_version remain unchanged. Self-overlap and adjacent half-open ranges are allowed. |
| PATCH concurrency | Version comparison, range update, database-clock updated_at and version increment happen in one UPDATE scoped by booking and resource. A stale version wins over an overlapping target (412). Two concurrent requests carrying the same version produce one 200 and one 412. Every success, even a no-op, increments the version. |
| PATCH `Idempotency-Key` | Ignored, including invalid values. The stored key remains untouched. After changing times, retrying POST with the original key and original times intentionally returns 422 `idempotency_mismatch`. |

On 412, GET the latest booking and make an explicit decision before sending a new
PATCH with its current ETag. PATCH does not enforce blackouts or move a booking
between resources. Wrong-parent and missing-row checks return 404 before PATCH
validation/preconditions. With an existing booking, missing If-Match takes
precedence over input validation; time validation runs before matching a supplied
tag. Successful responses preserve all non-time fields except the incremented
version and database-clock updated_at. All datetimes retain UTC-second precision.

The migration only adds `lock_version integer NOT NULL DEFAULT 1`; it is safe to
apply while the prior application version runs, including inserts that omit the
column. Deploy the migration before the new application. The overlap refactor
was committed independently with no behavior change (`a2506c3`); the full suite
passed before endpoint work began. No holds, blackout changes, soft-cancel, or
B8-B13 fixes are included.

Validation: endpoint regression tests failed before implementation. The existing
two-process worker now also drives an actual HTTP PATCH, holds its transaction,
and commits only after `pg_blocking_pids` proves the competing request is blocked.
Coverage proves conflict rollback, self-overlap, adjacency, no-op increments,
precondition precedence, retained keys/metadata and database-clock timestamps.
OpenAPI validation covers real endpoint responses, ETags, new error envelopes,
and the required If-Match request header, with negative mutation checks.

Full suite: **186 tests passed, 849 assertions** on PostgreSQL **17.11**, using
`--fail-on-risky`. Pint and `git diff --check` pass.


## Phase 6: resource, metadata and range hardening

Implemented on `fix/phase-6-hardening` (ranked #12: B8, B9, B11 and range
constraints). Contract source: [openapi.yaml](openapi.yaml).

| Endpoint | Before | After |
|---|---|---|
| All resource, booking and blackoutDate path parameters | Non-numeric or out-of-range IDs could cause database errors / 500 | Must match `[0-9]{1,18}`; anything else returns 404 `route_not_found`. Valid but missing IDs return 404 `not_found`. |
| POST `/api/resources/{resource}/bookings`, metadata | Only appointment_id retained; unknown keys silently dropped | Flat opaque object, at most 20 keys matching `^[A-Za-z0-9_]{1,40}$`; values are strings of at most 500 characters or strict integers. All valid keys and values retained, including empty strings and whitespace. appointment_id must be an integer. Violations return 422 `validation_failed`. |
| POST bookings, empty metadata | Empty array / omitted metadata accepted and returned as `[]` | Omitted, `{}` and `[]` are equivalent. Non-empty lists are rejected. All booking responses (POST/replay, list, GET one, PATCH) serialize empty metadata as `{}`, including legacy rows. No stored-row rewrite. |
| POST bookings, idempotency replay | Metadata array comparison depended on key order | Keys sorted on both sides before strict comparison; reordered keys replay with 200. Integer `7` and string `"7"` differ and return 422 `idempotency_mismatch`. |
| POST `/api/resources`, existing identity with different timezone | 200 with the stored timezone, silently ignoring the supplied timezone | 409 `timezone_mismatch`, with message/code; resource unchanged. Same timezone still returns 200. Unique-violation races re-select the winner and apply identical rules. |
| POST bookings and PATCH `/api/resources/{resource}/bookings/{booking}` | No duration sanity bound | At most 366 elapsed days (366 × 86400 seconds); longer ranges return 422 `validation_failed` on ends_at without a write. This is a sanity limit, not a consumer business rule. |
| `/api/user` | Unused Sanctum scaffold endpoint | Removed; returns 404 `route_not_found`. |

Metadata is opaque client reference data: stored and returned unchanged, never
interpreted, indexed or logged by the engine. Do not use it for personal
information. JSON object key order is not significant. No nested objects, lists,
booleans, floats or nulls are accepted as values.

PUT resource behavior is unchanged. Changing a timezone shifts existing
blackouts; that hazard is removed by the later blackout-range work.

Apply the additive migration before deploying the application. The CHECK rejects
empty ranges, unbounded ranges, and explicit infinite timestamp bounds. It
validates existing rows and fails loudly if any violate it, with no data rewrite.
The ALTER TABLE takes a table lock for validation; the previous application may
continue to use its existing finite, nonempty INSERT/UPDATE statements. Duration
is enforced only on new POST/PATCH requests; finite legacy ranges longer than
366 days remain valid. Down removes only the new CHECK.

Each behavior change was reproduced by failing tests before implementation.
Two-process resource creation tests synchronize with pg_blocking_pids and observe
real 23505 violations, proving matching lookup and timezone mismatch recovery.
Database tests cover empty, unbounded and explicit infinite ranges, validation of
bad legacy rows, and previous-writer compatibility. The cleanup commit removes
the unused InvalidAvailabilityException and /api/user route; both scaffold
ExampleTest files were already absent from main.

Validation: **231 tests passed, 998 assertions** on PostgreSQL **17.11**, with
`--fail-on-risky`. OpenAPI real-response validation, Pint and diff checks pass.


## Phase 7: blackout ranges and resource timezone removal

Implemented on `feat/phase-7-blackout-ranges` (ranked #7, first half of F3,
B11 supersession, and the Phase 6 route-ID carry-over fix). Contract source:
[openapi.yaml](openapi.yaml).

The only consumer is offline until further notice. Breaking contract changes
are intentional, and migrations do not need to remain compatible with the
previous application version. Update the consumer before bringing it online.

| Endpoint | Before | After |
|---|---|---|
| All ID paths | `[0-9]{1,18}` allowed zero and leading zeros; OpenAPI IDs were strings | `[1-9][0-9]{0,17}`; invalid IDs return 404 `route_not_found`. OpenAPI integer paths: minimum 1, maximum 999999999999999999. Valid absent IDs return 404 `not_found`. |
| GET/POST/DELETE `/api/resources/{resource}/blackout-dates[/{blackoutDate}]` | Resource-local date/time rows | Removed entirely; 404 `route_not_found`. No compatibility period. |
| POST `/api/resources/{resource}/blackouts` | No endpoint | Required starts_at/ends_at with explicit offsets, end after start, at most 366 elapsed days; optional nullable string note, max 255. 201 full stored object. Overnight, multi-day and overlapping ranges allowed. |
| GET `/api/resources/{resource}/blackouts` | No endpoint | All resource rows, or half-open overlap with paired optional from/to bounds using booking-list validation. Full unclipped objects; no ordering guarantee. Empty list is `[]`. |
| DELETE `/api/resources/{resource}/blackouts/{blackout}` | No endpoint | 204; missing row or wrong parent returns 404 `not_found`. |
| GET `/api/resources/{resource}/busy` | Converts local blackout dates/times using resource timezone | Reads booking/blackout ranges using the shared overlap scope, merges and clips them. Response shape and UTC format unchanged. |
| POST `/api/resources` | Required/returned timezone; differing timezone produced 409 `timezone_mismatch` | Accepts external_type/external_id only; 201 on creation, 200 on existing identity, including concurrent creation races. Returns id, external_type, external_id, created. Timezone input is ignored like other unknown fields. |
| PUT `/api/resources/{resource}` | Updates resource timezone | Removed; 404 `route_not_found`. |
| POST/PATCH bookings | Does not enforce blackouts | Unchanged: bookings may still overlap blackouts. |

Blackout objects contain exactly `id`, `resource_id`, `starts_at`, `ends_at`,
`note`, `created_at`, `updated_at`. All timestamps use standard UTC seconds with
`+00:00`. Blackouts have no PATCH, idempotency key, ETag or lock_version. Repeated
POSTs create independent rows, even with an Idempotency-Key header.

The consumer owns local-midnight and DST calculations. For a Chicago full-day
blackout on 2026-03-08, send `2026-03-08T00:00:00-06:00` through
`2026-03-09T00:00:00-05:00` (23 elapsed hours); on 2026-11-01, send
`2026-11-01T00:00:00-05:00` through `2026-11-02T00:00:00-06:00` (25 hours).

Migration order is create blackouts, SQL backfill using the old resource
timezone, drop blackout_dates, then drop resources.timezone. Full-day boundaries
are converted independently from local midnight to next local midnight; partial
rows use their local times. If either legacy time is null, the row remains a
full day, matching the previous busy behavior. Note and timestamps are retained;
blackout IDs are newly assigned. The composite GiST index has no exclusion
constraint; the finite/nonempty CHECK matches bookings. Rollbacks restore
structure only and do not recover the original local-date data or timezones.
Legacy notes over 255 characters fail the migration rather than being truncated.
Stop the old application before migrating and deploy the new application after.

No runtime resource-timezone use remains. Historical migrations, the backfill,
structure rollback and legacy migration fixtures necessarily retain timezone
references. Historical phase notes describe their original contracts; this
section supersedes their timezone and blackout-date contracts. Recurring
blackouts, bulk writes, external calendars and B13 are outside scope.

Validation: regression tests failed before each behavior implementation.
Migration tests assert exact Chicago/Tokyo partial-day instants, normal full-day
instants, both Chicago DST days, preserved fields, and the final removal order.
Database tests cover finite/nonempty ranges, overlaps, the GiST index and cascade
delete. Busy tests preserve the Phase 2 boundary cases and cover merging,
adjacency, clipping and isolation. Two-process creation coverage observes an
actual blocked INSERT and SQLSTATE 23505 before re-selecting the resource.
OpenAPI real-response and request validation accept integer ID paths.

Full suite: **258 tests passed, 1,105 assertions** on PostgreSQL **17.11**,
using `--fail-on-risky`. Pint and `git diff --check` pass.


## Phase 8: operability and small leftovers

Implemented on `feat/phase-8-operability`. No migrations or new infrastructure.

| Endpoint | Before | After |
|---|---|---|
| Authenticated `/api/*` routes | Unlimited requests | One budget per API key across routes; default 600/minute. Excess returns 429 `too_many_requests` plus `Retry-After` seconds. Invalid/inactive keys still return 401. |
| `/api/health`, `/api/ping` | Unauthenticated probes | Still unauthenticated and exempt from throttling. |
| Authenticated API-key usage | Writes `last_used_at` on every request | One conditional UPDATE changes it only when null or strictly more than 60 seconds old; freshness checked in SQL. |
| GET `/api/resources/{resource}/bookings` and `/blackouts` | No ordering guarantee | Range start ascending, then id ascending, with or without an overlap window. Full unclipped ranges and response shapes unchanged. |
| DELETE `/api/resources/{resource}/bookings/{booking}` | Unconditional delete; If-Match ignored | Optional one strong quoted lock_version (e.g. `"1"`), matching the current version in the same DELETE. Stale/malformed tags return 412 `precondition_failed` without deleting. Absent header preserves unconditional 204. Missing/wrong-parent rows return 404. |
| GET `/metrics` | No operational endpoint | Prometheus text format; independent bearer token, no API key. Unset/empty configured token returns 404; missing/wrong credentials return 401. |
| GET `/` | Unused welcome page | 404; welcome view removed. |

New environment variables:

| Variable | Default | Purpose |
|---|---|---|
| `API_RATE_LIMIT_PER_MINUTE` | `600` | Positive request budget per API key per minute, shared across authenticated routes. |
| `METRICS_STORAGE` | `apcu` | Adapter: `apcu` or `memory`; APCu unavailable/disabled falls back to memory. Tests explicitly use memory. |
| `METRICS_TOKEN` | Unset/empty | Independent scrape secret; leave empty to disable `/metrics` (404). |

The application uses its configured cache store for throttling. The production
repository default is `database` (`config/cache.php`, `.env.example`, and no
Compose override). Counts are shared across pods using the same database/cache
table and prefix. External production environment overrides are not visible in
this checkout; `file`/`array` overrides make counts local instead.

Metrics use `promphp/prometheus_client_php` 2.15.1 with APCu in production (extension
added to the FPM image), selected through `METRICS_STORAGE` (default `apcu`).
Tests explicitly select `memory`. Missing or disabled APCu falls back to memory;
this fallback does not persist across separate FPM requests. The request counter
`booking_engine_http_requests_total` and histogram
`booking_engine_http_request_duration_seconds` have `method`, `route`, `status`
labels. `route` is the URI template with its leading slash, or `unmatched`; raw
paths/query strings never become labels. Final rendered failures are counted.
Recording failures (including registry construction) are caught and logged at
warning level without changing the API response. Scrape requests themselves are excluded. APCu metrics are shared by FPM workers
in one pod, reset on restart/eviction, and are not shared between pods.

Scrape **HTTP port 8080, path `/metrics`** on each pod with
`Authorization: Bearer <METRICS_TOKEN>`. Port 9000 is FastCGI. Operational metrics
are deliberately excluded from OpenAPI; deployment configuration belongs in the
README. This phase changes no Kubernetes manifests.

Regression tests reproduced missing throttling, excessive usage writes, missing
metrics access/collection, unordered lists, ignored DELETE versions, and the
welcome page before implementing those behaviors. A real two-process PostgreSQL
race verifies DELETE rechecks If-Match after a competing PATCH commits. OpenAPI
real-response tests cover 429 and 412; the optional DELETE request header is
specified, alongside deterministic list ordering. The full PostgreSQL 17 suite
passes with both the default test array cache and production-default database cache, using `--fail-on-risky`: **291 tests, 1,263 assertions**. The production FPM
image builds successfully with APCu; separate FastCGI requests verify counters and
histograms persist across requests and bearer-protected scrapes are excluded.


## Phase 9: batch busy endpoint

Implemented on `feat/phase-9-batch-busy`; additive, with no migrations.

| Endpoint | Before | After |
|---|---|---|
| POST `/api/busy` | No endpoint | Fetch merged busy ranges for 1–100 resource IDs in one request. |
| GET `/api/resources/{resource}/busy` | Single-resource busy ranges | Behavior unchanged; shares merge and formatting code with the batch endpoint. |

Send `X-API-Key` and JSON:

```json
{"resource_ids": [42, 7, 42], "from": "2026-07-21T09:00:00-05:00", "to": "2026-07-21T18:00:00-05:00"}
```

The 200 response is an object wrapped in `busy`, with a string key per distinct
requested ID, in first-requested order. Resources without busy time have `[]`.
Each list exactly matches that resource's GET busy result for the same bounds:
bookings and blackouts are clipped to the window, sorted, and overlapping or
touching ranges merge. Timestamps use UTC seconds with `+00:00`.

```json
{"busy": {"42": [{"starts_at": "2026-07-21T14:00:00+00:00", "ends_at": "2026-07-21T15:00:00+00:00"}], "7": []}}
```

The input must be a list of 1–100 JSON integers; the limit applies before
deduplication. Numeric strings and floats are rejected. Both datetime bounds are
required with explicit offsets; `to` must follow `from`, with at most 366 elapsed
days (31,622,400 seconds). Invalid input returns 422 `validation_failed`. Any
unknown ID rejects the whole request, naming all missing IDs in
`errors.resource_ids`; no partial busy data is returned. Missing/invalid API keys
return 401 `unauthorized`. The batch consumes one request from the existing
per-key budget, regardless of ID count; excess returns 429 `too_many_requests`
with `Retry-After`.

The salon client can replace its per-stylist GET loop for "Any stylist" with this
request. The client owns availability and stylist selection. The engine returns
busy time only, with no free or available fields. No salon application changes
are included in this phase.

Busy-data loading uses exactly two queries: one bookings and one blackouts
`resource_id IN (...)` query using the existing overlap scope. Resource-existence
validation and authentication/throttling queries are separate. PHP groups and
merges each resource with the existing Interval logic.

Validation: full suite **329 tests passed, 1,422 assertions** on PostgreSQL
**17.11** with `--fail-on-risky`; Pint and `git diff --check` pass. Regression
coverage proves batch/single parity across three populated resources, ordered
deduplication and empty lists, validation failures, and exactly two busy-data
queries for 50 resources. OpenAPI request and real-response coverage includes
success, 401, 422 and 429, and rejects extra availability fields.


## Phase 10: slot holds (F1)

The salon checkout can hold a selected slot, then confirm after collecting details.
All endpoints below are relative to `/api`. Existing clients that omit hold_seconds
continue creating confirmed bookings. Consumers must accept two new booking fields.

| Surface | Contract change | Consumer action / errors |
| --- | --- | --- |
| POST `/resources/{resource}/bookings` | Optional integer `hold_seconds`, 60–900 inclusive; database `now() + duration` sets held expiry. Omitted creates confirmed with null expiry. | Invalid duration: 422 `validation_failed`. Holds block overlaps with 409 `booking_conflict`. |
| Booking objects | Required `status` (`held` or `confirmed`) and UTC `expires_at` (null when confirmed). | Preserve the ID and ETag; expiry display is informational, the database decides validity. |
| `Idempotency-Key` | Original `hold_seconds` participates in payload comparison even after confirmation. Matching live replay returns 200 without renewing expiry; changed duration or omission returns 422 `idempotency_mismatch`. | Retry the identical payload. A cleaned expired hold releases its key; a retry may create a fresh booking. |
| POST `/resources/{resource}/bookings/{booking}/confirm` | Live hold: 200, full confirmed object, new ETag/version. Already confirmed: 200, unchanged. | Expired (including cleaned): 410 `hold_expired`; wrong parent/missing: 404 `not_found`. Choose a slot again after 410. |
| Confirm `If-Match` | Optional, same single strong quoted version rules as DELETE. | Invalid/stale: 412 `precondition_failed`; refreshed ETag required when supplied on a second confirm. Omit for an unconditional idempotent retry. |
| GET `/resources/{resource}/busy`, POST `/busy`, GET booking list | Expired holds are absent, even before cleanup. Live holds are busy/listed. | Existing response containers are unchanged. Single-booking GET still returns a stored expired row. |
| PATCH booking | Resource-scoped expiry cleanup runs in the same transaction; live holds retain status and original expiry. | Existing required If-Match and errors are unchanged. An expired target removed by cleanup returns 404. |
| DELETE booking | Releases held and confirmed bookings alike. | Existing optional If-Match behavior is unchanged. Explicitly deleted live holds subsequently confirm as 404. |

Expiry uses PostgreSQL `now()` exclusively (the transaction clock), never PHP's clock.
Every INSERT and PATCH first removes expired holds for that resource in the same
transaction. Cleanup rolls back if the write fails. The exclusion constraint still
covers all stored booking rows, held and confirmed alike. No scheduler is needed.

One additive migration adds status (not null, default confirmed), nullable timestamptz
expiry, the state/expiry CHECK, and a private original duration column. Minimal
`expired_booking_holds` receipts retain booking/resource IDs and creation time so cleaned holds
can return 410 while unknown IDs return 404. Each receipt has a database-default
`created_at`; INSERT/PATCH cleanup also prunes that resource's receipts older than
24 hours. A confirm more than 24 hours after expiry may return 404 `not_found`
instead of 410 `hold_expired`. Retention runs from receipt creation during cleanup,
so 410 can persist longer when cleanup is delayed. Resource deletion removes its
remaining receipts. Existing rows default to confirmed. Deploy the migration before code.
Down removes the new fields and receipts; surviving held rows become ordinary
bookings for old code. There is no hold extension endpoint, webhook, or salon app
change in this phase.


## Phase 11: tenant isolation

Each API key now belongs to a tenant. Authentication resolves that tenant once per
request; the central `{resource}` binding returns only its resources, before input
validation or writes. Existing child-to-resource ownership checks remain in place.
Bookings, blackouts and hold receipts inherit tenant ownership through resources.

| Surface | Contract change | Consumer action / errors |
| --- | --- | --- |
| Existing keys and IDs | One migration creates `default` and backfills every existing API key and resource, preserving IDs and key hashes. | Existing clients keep their keys and requests unchanged. |
| All resource and child routes | The key can only access its tenant's data. Foreign resource IDs and children under the wrong resource are indistinguishable from missing IDs. | 404 `not_found`, never a tenant-related 403. Use IDs obtained with your tenant's key. |
| POST `/resources` | External identity is unique on `(tenant_id, external_type, external_id)`. The same external pair in another tenant creates a separate resource (201). | Persist your tenant's returned ID; repeat within the same tenant returns 200. Client-supplied tenant fields cannot select another tenant. |
| POST `/busy` | Foreign IDs are treated as missing. A mixed batch rejects the whole request and names only foreign/missing IDs in `errors.resource_ids`. | 422 `validation_failed`; no partial busy result. Send only your tenant's IDs. |
| Idempotency and holds | Replay, overlap, confirmation, expiry and cleanup remain resource-scoped. Keys and slots do not collide across tenants' separate resources. | Existing `Idempotency-Key`, `If-Match`, ETag and hold contracts remain unchanged. |
| CLI provisioning | `tenant:create {name}` creates a unique tenant. `apikey:generate --name=... --tenant=...` requires an existing tenant by name. | Update provisioning scripts to supply `--tenant=default` or the new business's name. Missing/unknown tenant fails; deactivate/reactivate continue using `--name`. |
| JSON and headers | Response shapes and authentication header remain unchanged; no tenant selector is added. | No response parser change required. |

Resource and API-key tenant foreign keys are NOT NULL after backfill. Batch resource
lookups and both booking/blackout `resource_id IN (...)` queries apply the tenant
predicate. Busy-data loading still uses two overlap queries.

Pause API writes for the migration/code deployment and resume with both applied;
old writers cannot populate the required tenant columns. PostgreSQL executes the
migration transactionally. Down restores global external-pair uniqueness before
removing tenant columns, and fails atomically if cross-tenant duplicates exist.
Resolve duplicate identities before attempting rollback.

Per-tenant rate limits/metrics, cross-tenant admin endpoints and PostgreSQL
row-level security are outside this phase.

Validation: full suite **362 tests passed, 1,751 assertions** on disposable
PostgreSQL **17.11** with `--fail-on-risky`, including real database race tests.
The router-derived route sweep verifies foreign parent/child IDs return 404 and
leave business data unchanged. Additional coverage proves separate external
identities, batch query scoping, replay/hold isolation, legacy backfill, database
constraints, central untyped bindings, provisioning lifecycle and atomic rollback
refusal. Pint and `git diff --check` pass.


## Provisioning and resource identity

Implemented on `fix/provisioning-and-identity-gaps`. Contract source:
[openapi.yaml](openapi.yaml).

| Surface | Before | After |
| --- | --- | --- |
| POST `/resources`, `external_id` | JSON integer only | JSON integer, or a string of 1-255 characters from `[A-Za-z0-9._:-]` (integers, UUIDs, ULIDs, `stylist:12`). Other strings, floats, booleans and arrays return 422 `validation_failed`. |
| `external_id` in resource and booking responses | Integer | Always a string, e.g. `"123"`. Integer `42` and string `"42"` are the same identity (200 on the second call). |
| POST `/resources`, `external_type` | Any string; over 255 characters returned 500 | 1-255 characters; longer values return 422 `validation_failed`. |
| `apikey:deactivate`, `apikey:reactivate` | `--name` only, first match across all tenants | Require `--name` and `--tenant`; affect only that tenant's key. A missing option or unknown key prints an error and exits non-zero instead of throwing. |
| `apikey:generate` | Duplicate names allowed | Fails when the tenant already has a key with that name. Names stay reusable across tenants. |

**Consumer action:** parse `external_id` as a string. Clients that send integers
need no request change.

**Migrations:** `api_keys` gains a unique `(tenant_id, name)` index; the migration
stops with a list of offenders if duplicates already exist. `resources.external_id`
and `bookings.external_id` become `varchar(255)`, converting existing integers to
their decimal text in place (indexes are rebuilt; the tables are locked briefly).
The previous application keeps working against the new schema, so the migration
can run before the new image. Rolling back the column change fails atomically once
any non-numeric id has been stored.


## Bounded lists, soft cancel, resource deactivation, blackout idempotency

Implemented on `feat/bounded-lists-soft-cancel-deactivation`. Contract source:
[openapi.yaml](openapi.yaml).

| Surface | Before | After |
| --- | --- | --- |
| GET `/resources/{resource}/bookings`, GET `/resources/{resource}/blackouts` | `from`/`to` optional; no window returned every row | `from` and `to` required, at most 366 elapsed days apart. Missing, incomplete or longer windows return 422 `validation_failed`. |
| DELETE `/resources/{resource}/bookings/{booking}` | Hard delete; a second DELETE returned 404 | Soft cancel, still 204: `status` becomes `cancelled`, `cancelled_at` is set, `expires_at` is cleared and `lock_version` increments. Repeating it returns 204 unchanged, even with a stale If-Match. The slot is free immediately. |
| Booking objects | `status` was `held` or `confirmed` | `status` can also be `cancelled`; new nullable `cancelled_at` on every booking object. |
| GET bookings list | n/a | Excludes cancelled bookings unless `include_cancelled=true` (or `1`). Expired holds are never listed. |
| GET single booking | 404 after delete | Returns the cancelled booking. |
| PATCH or confirm a cancelled booking | 404 after delete | 409 `booking_cancelled`; nothing changes. PATCH reports this before checking If-Match. |
| POST bookings, retrying the key of a cancelled booking | 201 (the old row was gone) | 200 replay of the cancelled booking; a different payload is 422 `idempotency_mismatch`. |
| GET `/resources/{resource}` | 404 route | 200 `{id, external_type, external_id, active, deactivated_at}`. |
| PATCH `/resources/{resource}` | 404 route | `{"active": false}` deactivates, `{"active": true}` reactivates; repeats keep the original `deactivated_at`. 422 if `active` is missing or not boolean. |
| PUT `/resources/{resource}` | 404 `route_not_found` | 405 `method_not_allowed`, because the path now exists. |
| POST `/resources` response | `{id, external_type, external_id, created}` | Adds `active` and `deactivated_at`. Finding a deactivated resource returns it with `active: false`; it is not reactivated. |
| Writes on a deactivated resource | n/a | POST/PATCH bookings, confirm, POST blackouts return 409 `resource_inactive`. Reads, busy queries, matching idempotent replays, already-confirmed confirm retries, cancellations and blackout deletes still work. |
| POST `/resources/{resource}/blackouts` | `Idempotency-Key` ignored | Optional key with the booking rules: a matching retry (UTC-second times and note) returns 200 with the stored blackout, a different payload returns 422 `idempotency_mismatch`, and an invalid key returns 422 `validation_failed`. Deleting the blackout frees the key. Blackout objects gain `idempotency_key`. |

**Consumer action:** send a window on every booking and blackout list. Treat
`status: cancelled` as a valid booking state. Read `active` before offering a
resource. Handle 409 `resource_inactive` and `booking_cancelled`.

**Migrations (three, all transactional):**

- `blackouts.idempotency_key` with a partial unique index on `(resource_id, idempotency_key)`.
- `resources.deactivated_at`, nullable, so no backfill is needed.
- `bookings.cancelled_at`, plus two constraint changes. The state CHECK gains
  the `cancelled` state, and `bookings_no_overlap` is rebuilt as a partial
  exclusion constraint that ignores cancelled rows. Rebuilding the GiST index locks
  `bookings` briefly. The previous application still works against this schema,
  because it never writes `cancelled`. Rolling back fails atomically while any
  cancelled booking exists.

Concurrency: booking creation, reschedule, confirm and blackout creation take
`SELECT … FOR SHARE` on the resource row inside their transaction, and
deactivation is an `UPDATE` of that row. One of them therefore waits for the
other. The foreign key's own lock (`FOR KEY SHARE`) would not have blocked it.


## Booking groups

Implemented on `feat/booking-groups`. Contract source: [openapi.yaml](openapi.yaml).
Additive apart from one new field on every booking.

| Surface | Contract |
| --- | --- |
| POST `/booking-groups` | `members`: 1-10 of `{resource_id, starts_at, ends_at, metadata?}`, optional `hold_seconds` (60-900), optional `Idempotency-Key` (tenant-scoped). All members are created in one transaction or none are. 201 with the group and `ETag`. Overlap with live bookings: 409 `booking_conflict` with `conflicts: [{member, resource_id}]` naming every clashing member (`member` = index in the request). Unknown or foreign resource: 422 on `members.N.resource_id`. Two members overlapping on one resource: 422 on the later member's `starts_at` (back-to-back is fine). Deactivated resource: 409 `resource_inactive`. |
| Idempotent replay | Same key with the same `hold_seconds` and the same members in the same order (resource, UTC-second times, metadata) returns 200 with the stored group, including a cancelled one. Anything else: 422 `idempotency_mismatch`. A key whose group expired may be reused. |
| GET `/booking-groups/{group}` | `{id, status, hold_seconds, expires_at, cancelled_at, idempotency_key, lock_version, created_at, updated_at, members[]}`. `status` is `held`, `confirmed`, `cancelled` or `expired`; members are full booking objects in request order. |
| PATCH `/booking-groups/{group}` | `If-Match` with the group version is required (428 / 412). `members` must list every member exactly once as `{booking_id, starts_at, ends_at}` (422 otherwise). Every member moves or none does; a member may move into a sibling's old time. Overlaps with other bookings: 409 `booking_conflict` with `conflicts`. Cancelled: 409 `booking_cancelled`. Expired: 410 `hold_expired`. Members keep their status and hold expiry. |
| POST `/booking-groups/{group}/confirm` | Confirms every member. Already confirmed: 200 unchanged. Expired: 410. Cancelled: 409 `booking_cancelled`. Deactivated resource: 409 `resource_inactive`. Optional `If-Match`. |
| DELETE `/booking-groups/{group}` | Soft-cancels every member, 204. Repeat or expired: 204 unchanged. Optional `If-Match` (412 when stale). |
| Booking objects everywhere | New nullable `group_id`. |
| Single-booking PATCH, DELETE, confirm on a group member | 409 `booking_in_group`; change it through its group. GET still works. |
| Hold expiry | Cleanup on any resource removes every member of an expired held group, so a group never expires by halves. |

**Consumer action:** use groups whenever one appointment needs more than one
resource. Read `group_id` on bookings, and send member changes to the group.

**Migration:** creates `booking_groups` and adds `bookings.group_id` and
`group_position`. Both are nullable, so the previous application keeps working.
No unique or exclusion index is added to `bookings`, so the order in which
Postgres checks overlap and idempotency is unchanged.

**How a group reschedule stays atomic:** Postgres checks the overlap constraint
row by row, so moving members one at a time would clash a member's new time with
a sibling's old time. Inside the transaction the members are first parked as
cancelled, which the constraint ignores, then written back one by one with their
new times. Only overlaps with other bookings can fail, and any failure rolls back
the whole move. Writers lock resources in id order so two groups that share
resources wait for each other instead of deadlocking.


## Booking search

Implemented on `feat/booking-search`. Additive. Contract source: [openapi.yaml](openapi.yaml).

| Surface | Contract |
| --- | --- |
| POST `/bookings/search` | `{resource_ids, from, to, include_cancelled?}`. 1-100 integer IDs, deduplicated in request order; required window with explicit offsets, at most 366 days. Returns `{"bookings": {"<id>": [Booking, ...]}}` with one key per distinct resource in request order, empty lists included. Each list matches GET `/resources/{resource}/bookings` for the same window: overlapping, unclipped, ordered by start then id, expired holds never listed, cancelled ones only with `include_cancelled: true`. Any unknown or foreign ID: 422 `validation_failed` naming them in `errors.resource_ids`, with no partial result. One query; counts as one request against the rate limit. |


## Hold extension

Implemented on `feat/hold-extend`. Additive. Contract source: [openapi.yaml](openapi.yaml).

| Surface | Contract |
| --- | --- |
| POST `/resources/{resource}/bookings/{booking}/extend` | Body `{"extend_seconds": 60-900}`, `If-Match` required (428 missing, 412 stale). Moves `expires_at` later on the database clock and increments `lock_version`; 200 with the booking and its new `ETag`. |
| POST `/booking-groups/{group}/extend` | The same for every member of a held group at once; 200 with the group and its new `ETag`. |
| Lifetime cap | A hold may never last more than 30 minutes (1800 seconds) after it was created. An extension past that returns 422 `validation_failed` on `extend_seconds` and changes nothing. It is never shortened to fit. |
| Errors | Lapsed hold: 410 `hold_expired`, including after cleanup removed it. A hold cannot be revived. Confirmed: 409 `booking_not_held`. Cancelled: 409 `booking_cancelled`. Group member through the single endpoint: 409 `booking_in_group`. Deactivated resource: 409 `resource_inactive`. |
| Idempotent replay of the original POST | Unchanged: compares the original `hold_seconds` and never renews or reflects an extension's expiry change. |

No migration.


## Bulk blackouts

Implemented on `feat/bulk-blackouts`. Additive. Contract source: [openapi.yaml](openapi.yaml).

| Surface | Contract |
| --- | --- |
| POST `/blackouts/bulk` | `{"items": [{resource_id, starts_at, ends_at, note?, idempotency_key?}, ...]}`, 1-500 items, each validated like a single blackout, on any of your resources. One transaction: every item is written or none is. 200 with `created`, `replayed` and `blackouts` (every item, in request order). |
| Idempotency | Per item, scoped to its resource and shared with `Idempotency-Key` on single blackout creation. An existing key with the same UTC-second times and note is returned as stored and counted in `replayed`. A key with a different payload: 422 `idempotency_mismatch` with `items` listing those indices; nothing is written. The same key twice on one resource in one request: 422 on `items.N.idempotency_key`. |
| Errors | Unknown or foreign resource: 422 on `items.N.resource_id`. Deactivated resource: 409 `resource_inactive`. Nothing is written in either case. |

**Consumer action:** expand recurring time off ("closed every Monday", lunch
breaks, a vacation) into concrete ranges over a rolling horizon, and send them
with stable keys such as `closed-<resource>-<date>`. Re-running the job only
creates what is new. The engine stores no recurrence rules. No migration.


## Booking lookup

Implemented on `feat/booking-lookup`. Additive. Contract source: [openapi.yaml](openapi.yaml).

| Surface | Contract |
| --- | --- |
| GET `/bookings/lookup` | Exactly one of `idempotency_key`, or `metadata_key` with `metadata_value`; optional `resource_id`. Returns `{"bookings": [...], "has_more": bool}`: at most 100 full booking objects across the tenant's resources, newest first (`created_at`, then `id`). Cancelled bookings are included; expired holds are not. |
| `idempotency_key` | Matches a single booking's key, and the members of a booking group created with that key. The same key on several resources returns all of them. |
| `metadata_key` / `metadata_value` | Matches bookings whose metadata contains that pair. A numeric value matches both string and integer storage (`1001` finds `1001` and `"1001"`); leading zeros match strings only. |
| Errors | No lookup, both kinds, or half a metadata pair: 422 `validation_failed`. Unknown or foreign `resource_id`: 422 on `resource_id`. |

**Migration:** adds a GIN index (`jsonb_path_ops`) on `bookings.metadata` and a
partial index on `bookings.idempotency_key`. Neither is unique or an exclusion
index, so the insert-time check order is unchanged. Building the indexes locks
writes to `bookings` briefly. The previous application is unaffected.

## Webhooks

Implemented on `feat/webhooks`. Additive. Contract source: [openapi.yaml](openapi.yaml).

| Surface | Contract |
| --- | --- |
| POST `/webhooks` | `{"url", "events": [...], "description"?}`. 201 with the webhook and `secret` (`whsec_…`), shown only here. At most 10 per tenant. |
| URL rules | https, port 443, a hostname rather than an IP, every resolved address public. Private, loopback, link-local, carrier-grade NAT (100.64.0.0/10), cluster and `.local`-style names: 422 on `url`. Checked again before each delivery; the connection goes to the address that passed. |
| GET/PATCH/DELETE `/webhooks/{webhook}` | Read; change `url`, `events`, `description`, `active`; delete with history. Tenant-scoped: another tenant's id is 404. |
| POST `/webhooks/{webhook}/test` | 202 `{"event_id"}`; queues `webhook.test` to that webhook. Switched off: 409 `webhook_disabled`. |
| GET `/webhooks/{webhook}/deliveries` | The 50 latest deliveries: status (`pending`, `delivered`, `failed`), attempts, last status code and error. |
| Delivery | POST, JSON body `{"id", "type", "created_at", "data"}`. Headers `Booking-Engine-Signature: t=<unix>,v1=<hex HMAC-SHA256 of "<t>.<body>">`, `Booking-Engine-Event-Id`, `Booking-Engine-Event-Type`. A 2xx answer within 5 seconds counts as delivered; redirects are not followed. Retries after 1 min, 5 min, 30 min, 2 h, 6 h, 12 h, then failed. The same event can arrive more than once: de-duplicate on `id`. Events are kept 7 days. |
| `data` | `{"booking": {...}}` or `{"booking_group": {..., "members": [...]}}` with id, resource and external ids, status, times, `group_id` and `lock_version`. Metadata is not included. `hold_expired` events carry status `expired`. |

**Consumer action:** none required. To receive events, register a webhook, verify
the signature on each request, reply 2xx quickly, and ignore an event `id` you
have already handled. Order is not guaranteed across retries: compare
`lock_version` before applying an older event over newer state.

**Migration:** creates `webhook_endpoints`, `webhook_events` and
`webhook_deliveries`, and a partial index on held bookings' `expires_at`. None is
a unique or exclusion index on `bookings`. The previous application is
unaffected: it writes no events, and the tables stay empty until a webhook is
registered.

**Deployment:** run `php artisan webhooks:work` as its own long-running process
(one replica is enough; more are safe). Without it, events queue up undelivered
and holds still expire lazily on the next write, as before.

## Booking series

Implemented on `feat/booking-series`. Additive. Contract source: [openapi.yaml](openapi.yaml).

| Surface | Contract |
| --- | --- |
| POST `/booking-series` | `{"mode"?, "metadata"?, "occurrences": [{"members": [...]}]}`; 1–52 occurrences within 366 days, members as for groups. Each occurrence becomes a confirmed group. `partial` (default): 201 with per-occurrence `result` `booked` or `conflict`; 409 `booking_conflict` with `occurrences` when none fits. `all_or_nothing`: 409 on any conflict. Members overlapping anywhere in the series on one resource: 422. Idempotency-Key per tenant; replay returns the stored outcome. |
| GET `/booking-series/{series}` | The series with every occurrence's result and current group. |
| DELETE `/booking-series/{series}` | `?from_occurrence=N` cancels N and later; without it, every occurrence not yet started. 204; optional If-Match. |
| Booking group object | Gains `series_id` and `series_occurrence` (both null outside a series). |
| Webhooks | New `booking_series.created` and `booking_series.cancelled`; `booking_group` payloads gain `series_id` and `series_occurrence`. |

**Consumer action:** clients that validate group responses against a pinned copy
of the spec (the salon demo's contract test) must refresh it, because
`BookingGroup` has `additionalProperties: false` and two new required fields.

**Migration:** creates `booking_series`, adds nullable `series_id` and
`series_occurrence` to `booking_groups` with a partial unique index. Nothing on
`bookings` changes, so the overlap constraint and busy queries are untouched.

## Rejecting blackouts

Implemented on `feat/reject-blackouts`. Additive: requests without the flag behave as before. Contract source: [openapi.yaml](openapi.yaml).

| Surface | Contract |
| --- | --- |
| POST and PATCH bookings, POST and PATCH `/booking-groups`, POST `/booking-series` | Optional boolean `reject_blackouts` (default false). When true, a requested time overlapping a blackout is refused. |
| 409 `blackout_conflict` | New code, returned only when the flag was sent and blackouts are the only clashes. Any overlap with a booking keeps `booking_conflict`. |
| `conflicts` entries (groups, series) | Gain `"reason": "blackout"` for blackout clashes; booking clashes are unchanged and carry no `reason`. |
| Idempotency-Key | The flag is not stored or compared; a matching retry returns the original result. |

Confirming or extending a hold does not check blackouts, and a blackout added after
a booking never changes it.

**Consumer action:** none unless you send the flag. To use it, handle
`blackout_conflict` like `booking_conflict` (offer another slot), and refresh any
pinned copy of the spec.

**Migration:** none.
