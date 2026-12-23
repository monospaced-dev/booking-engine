# Booking Engine API guide

*How to use the booking engine API from another app. Last updated Dec 12, 2026. The editable copy is a Claude Doc; this is a Markdown export.*

## Overview

Booking Engine stores time that is taken and tells you when something is busy. It guarantees that two bookings for the same thing can never overlap, even when requests race each other.

It deliberately knows nothing about your business. It has no opening hours, services, prices, staff rules or customers. Your application owns all of that, turns busy time into the free slots it wants to offer, and uses Booking Engine to claim those slots safely.

| Concept | What it is |
| --- | --- |
| Tenant | Your account. Your API key belongs to one tenant, and you only ever see your tenant's data. |
| Resource | Anything that can be booked: a stylist, a chair, a room, an inspector. You register it with your own type and ID. |
| Booking | A time range taken on one resource. Confirmed bookings on a resource never overlap. |
| Hold | A booking that expires on its own after 60–900 seconds unless you confirm it. Use it to reserve a slot during checkout. |
| Blackout | Time a resource is unavailable for reasons other than a booking: lunch, vacation, a holiday. Blackouts may overlap bookings and each other. |
| Busy range | The merged result of bookings and blackouts in a window, returned in UTC. Free time is everything else in the window. |

Rule of thumb: your app decides what *could* be booked; Booking Engine decides what *is* booked.

## Getting started

You need two things from the operator: the base URL and an API key. Keys are issued per tenant and shown once, so store yours in a secret manager.

Every request except `/health` and `/ping` sends the key in the `X-API-Key` header. All paths below are relative to the base URL, which ends in `/api`.

```bash
export BE_URL=https://booking.example.com/api
export BE_KEY=<your 64-character key>
```

1. Check you can reach the service. This needs no key and returns `{"status":"ok"}`.

   ```bash
   curl -s $BE_URL/health
   ```
2. Register something bookable. Use your own type and ID; calling this again with the same pair returns the same resource.

   ```bash
   curl -s -X POST $BE_URL/resources \
     -H "X-API-Key: $BE_KEY" -H "Content-Type: application/json" \
     -d '{"external_type":"stylist","external_id":"stylist-12"}'
   # 201 {"id":42,"external_type":"stylist","external_id":"stylist-12","active":true,"deactivated_at":null,"created":true}
   ```
3. Book an hour on it, using the `id` you got back.

   ```bash
   curl -s -X POST $BE_URL/resources/42/bookings \
     -H "X-API-Key: $BE_KEY" -H "Content-Type: application/json" \
     -H "Idempotency-Key: appt-1001" \
     -d '{"starts_at":"2026-12-18T10:00:00-06:00","ends_at":"2026-12-18T11:00:00-06:00"}'
   ```
4. Ask when the resource is busy that day.

   ```bash
   curl -s "$BE_URL/resources/42/busy?from=2026-12-18T00:00:00-06:00&to=2026-12-19T00:00:00-06:00" \
     -H "X-API-Key: $BE_KEY"
   # [{"starts_at":"2026-12-18T16:00:00+00:00","ends_at":"2026-12-18T17:00:00+00:00"}]
   ```

Keep the resource `id` in your own database next to the record it represents; every other call uses it.

## Conventions

These rules apply to every endpoint, so it is worth reading them once before building against the API.

### Times

- **Every datetime you send needs an explicit offset:** `2026-12-18T10:00:00Z` or `2026-12-18T10:00:00-06:00`. A time without one (`2026-12-18T10:00:00`) is rejected with 422, because it is ambiguous.
- **Every datetime you receive is UTC at whole seconds,** for example `2026-12-18T16:00:00+00:00`. Convert to local time in your app.
- **Ranges are half-open,** `[start, end)`. A booking ending at 11:00 and another starting at 11:00 do not overlap.
- **Resources have no time zone.** Your app works out local midnight, opening hours and daylight-saving changes, then sends exact instants.
- **Sanity limits:** a booking or blackout may last at most 366 days, and a list or busy window may span at most 366 days. These are guard rails, not business rules.

### Errors

Every error has the same body shape: a readable `message` and a stable `code` to branch on. Validation errors add a field-by-field `errors` object.

```json
{"message": "Requested time overlaps an existing booking for this resource.", "code": "booking_conflict"}
```

IDs that belong to another tenant behave exactly like IDs that don't exist: 404 `not_found`. The full list of codes is in the reference at the end.

### Retries: Idempotency-Key

Send an `Idempotency-Key` header when creating a booking or blackout, so a retry after a timeout can't create a duplicate. Use 1–128 letters, digits, `_` or `-`; your own record ID works well (`appt-1001`).

- Same key, same payload: you get the original row back with 200 instead of 201, even if both requests raced each other.
- Same key, different payload: 422 `idempotency_mismatch`, and nothing changes.
- Keys are scoped to one resource.

### Concurrent edits: ETag and If-Match

Each booking carries a `lock_version` that increases on every change, also returned as an `ETag` header (`"3"`). To change a booking safely, send that value back as `If-Match: "3"`. If someone else changed it first, you get 412 `precondition_failed`: re-read it, decide, then try again with the new ETag.

### Rate limits

Each API key gets 600 requests per minute by default, shared across all endpoints. Above that you get 429 `too_many_requests` with a `Retry-After` header in seconds.

## Resources

A resource is your handle for anything bookable. Register it once, keep its `id`, and deactivate it when it stops taking bookings.

### Register or find: POST /resources

| Field | Type | Notes |
| --- | --- | --- |
| `external_type` | string, 1–255 chars | Your category, e.g. `stylist`, `room` |
| `external_id` | integer, or string of 1–255 chars from `A-Z a-z 0-9 . _ : -` | Your own ID: integers, UUIDs, ULIDs, `stylist:12` |

The pair is unique within your tenant, so this call is safe to repeat: the first call returns **201** with `created: true`, and later calls return **200** with the same `id` and `created: false`. `42` and `"42"` count as the same ID, and `external_id` always comes back as a string.

```json
{"id": 42, "external_type": "stylist", "external_id": "stylist-12", "active": true, "deactivated_at": null, "created": true}
```

### Get: GET /resources/{resource}

Returns the same object without `created`. Check `active` before offering a resource to your users.

### Deactivate or reactivate: PATCH /resources/{resource}

Send `{"active": false}` when a stylist leaves or a room closes, and `{"active": true}` to bring it back. Repeating either is harmless; the original `deactivated_at` is kept.

While a resource is deactivated:

- **Refused with 409 `resource_inactive`:** new bookings, reschedules, confirming a hold, new blackouts.
- **Still works:** every read and busy query, retries of requests that already succeeded, cancelling bookings, deleting blackouts.

Registering the same pair again returns the deactivated resource with `active: false`; it is never reactivated by accident. Nothing is ever deleted, so history stays intact.

## Bookings

A booking claims a time range on one resource. The database itself refuses any booking that overlaps another live booking on the same resource, so you never need to check first and then insert.

### Create: POST /resources/{resource}/bookings

| Field | Required | Notes |
| --- | --- | --- |
| `starts_at`, `ends_at` | yes | Explicit offsets; end after start; at most 366 days long |
| `hold_seconds` | no | 60–900. Creates a **hold** that expires on its own; leave it out for a confirmed booking |
| `reject_blackouts` | no | `true` refuses the write if a requested time overlaps a blackout. Default `false` |
| `metadata` | no | Flat object of up to 20 keys (letters, digits, `_`, max 40 chars); values are strings up to 500 chars or integers. Stored and returned untouched. Use it for references like `{"appointment_id": 1001}`, never for personal information |

Send an `Idempotency-Key` header too (see Conventions). Responses:

- **201** with the full booking and an `ETag` header.
- **409 `booking_conflict`** if the time overlaps another live booking.
- **409 `blackout_conflict`** if you sent `reject_blackouts` and the time overlaps a blackout (and no booking).
- **409 `resource_inactive`** if the resource is deactivated.

```json
{
  "id": 7001, "resource_id": 42, "external_type": "stylist", "external_id": "stylist-12",
  "starts_at": "2026-12-18T16:00:00+00:00", "ends_at": "2026-12-18T17:00:00+00:00",
  "status": "confirmed", "expires_at": null, "cancelled_at": null, "lock_version": 1,
  "metadata": {"appointment_id": 1001}, "idempotency_key": "appt-1001",
  "created_at": "2026-12-11T20:30:00+00:00", "updated_at": "2026-12-11T20:30:00+00:00"
}
```

By default, blackouts do **not** block bookings, so staff can still squeeze someone in during time off. For customer-facing booking, send `"reject_blackouts": true`. Checking the busy ranges first isn't enough on its own: a blackout can be added between your check and your booking.

The flag applies to that one request:

- It works on creating and rescheduling bookings and groups, and on creating series.
- A blackout added **after** the booking never changes it. List the bookings in that window and decide what to do with them.
- Confirming a hold doesn't check blackouts, so a customer who is paying keeps the slot.
- It isn't part of the `Idempotency-Key` comparison: a retry returns the original booking, even if a blackout was added since.

### Holds and confirm: POST /resources/{resource}/bookings/{booking}/confirm

A hold blocks the slot like any booking until `expires_at`, measured on the server's clock. Confirm it once payment or the form succeeds:

- **200:** the booking is now `confirmed` and `expires_at` is cleared. Repeating the confirm also returns 200.
- **410 `hold_expired`:** you were too late, and the slot may already be someone else's.
- **409 `booking_cancelled`:** the hold was cancelled.
- **409 `resource_inactive`:** the resource was deactivated.

Expired holds disappear from lists and busy time automatically. If checkout needs longer, extend the hold before it lapses (below).

### Extend a hold: POST /resources/{resource}/bookings/{booking}/extend

Send `{"extend_seconds": 600}` (60–900) with `If-Match` set to the booking's ETag. The hold's `expires_at` moves later by that much, and you get the booking back with a new ETag.

- **Cap:** a hold never lives more than 30 minutes after it was created. Asking past that returns 422 on `extend_seconds`, and nothing changes. It is never shortened to fit.
- **410 `hold_expired`:** the hold already lapsed. Expired holds can't be revived; take a new one.
- **409:** `booking_not_held` for a confirmed booking, `booking_cancelled`, `booking_in_group` for a group member, or `resource_inactive`.

Held groups use `POST /booking-groups/{group}/extend` with the same body; every member moves together.

### List: GET /resources/{resource}/bookings?from=&to=

Returns bookings overlapping the window, sorted by start time; they are not clipped to the window. `from` and `to` are required and at most 366 days apart. Cancelled bookings are left out unless you add `include_cancelled=true`. Expired holds are never listed.

### Get one: GET /resources/{resource}/bookings/{booking}

Returns the booking in any status, including cancelled, with its current `ETag`.

### Reschedule: PATCH /resources/{resource}/bookings/{booking}

Send new `starts_at` and `ends_at` with `If-Match` set to the booking's current ETag (required). The move is atomic: you never lose the old slot before the new one is secured, and a booking may move into time that overlaps its own old range.

| Status | Code | Meaning |
| --- | --- | --- |
| 200 | – | Moved; `lock_version` increased |
| 409 | `booking_conflict` | New time overlaps another booking; nothing changed |
| 409 | `blackout_conflict` | You sent `reject_blackouts` and the new time overlaps a blackout; nothing changed |
| 409 | `booking_cancelled` | Cancelled bookings can't move |
| 409 | `resource_inactive` | Resource is deactivated |
| 412 | `precondition_failed` | Someone changed it since you read it |
| 428 | `precondition_required` | You left out If-Match |

Only the times change. A booking cannot move to a different resource; cancel it and create a new one.

### Cancel: DELETE /resources/{resource}/bookings/{booking}

Returns **204**. The booking is kept with `status: cancelled` and a `cancelled_at` time, and its slot is free immediately. Cancelling twice is harmless. `If-Match` is optional: send it to cancel only if nobody changed the booking since you read it (otherwise 412). Retrying the original POST with the same idempotency key returns the cancelled booking rather than creating a new one, so use a new key to rebook.

### Find by your reference: GET /bookings/lookup

Use this to reconcile after a timeout ("did my POST go through?") or to trace an appointment. Send exactly one of:

- `?idempotency_key=appt-1001` matches the booking created with that key, and the members of a booking group created with it.
- `?metadata_key=appointment_id&metadata_value=1001` matches bookings whose metadata holds that pair. A number matches whether you stored it as `1001` or `"1001"`.

Add `&resource_id=42` to narrow to one resource. You get your tenant's matches, newest first:

```json
{"bookings": [ /* booking objects */ ], "has_more": false}
```

At most 100 come back; `has_more` says whether there are more. Cancelled bookings are included, so you can see what happened. Expired holds are not.

### Search across resources: POST /bookings/search

Use this for a front-desk day view: the bookings of up to 100 resources in one call.

```json
{"resource_ids": [42, 43, 44], "from": "2026-12-18T00:00:00-06:00", "to": "2026-12-19T00:00:00-06:00", "include_cancelled": false}
```

You get one entry per resource in the order you asked, empty lists included:

```json
{"bookings": {"42": [ /* booking objects */ ], "43": [], "44": [ /* ... */ ]}}
```

Each list matches what the single-resource list returns for the same window: overlapping bookings, unclipped, sorted by start time, expired holds never included, and cancelled ones only with `include_cancelled: true`. The window is required and at most 366 days. If any ID is unknown, the whole request returns 422 and `errors.resource_ids` names the unknown IDs.

## Booking groups

A booking group books several resources at once: either every booking is created or none are. Use one whenever an appointment needs more than one thing, such as a stylist and a chair, or a colour with one stylist followed by a blowout with another.

### Create: POST /booking-groups

```json
{
  "hold_seconds": 600,
  "members": [
    {"resource_id": 42, "starts_at": "2026-12-18T10:00:00-06:00", "ends_at": "2026-12-18T11:00:00-06:00", "metadata": {"appointment_id": 1001}},
    {"resource_id": 77, "starts_at": "2026-12-18T10:00:00-06:00", "ends_at": "2026-12-18T11:00:00-06:00"}
  ]
}
```

| Field | Required | Notes |
| --- | --- | --- |
| `members` | yes | 1–10 bookings, each with the same fields as a single booking plus `resource_id` |
| `hold_seconds` | no | 60–900. Holds every member until one shared expiry |
| `reject_blackouts` | no | `true` refuses the write if a requested time overlaps a blackout. Default `false` |

Rules and responses:

- **201** with the group and an `ETag` header. Members come back in the order you sent them.
- **409 `booking_conflict`** if any member overlaps a live booking. Nothing is created, and `conflicts` names every member that clashed by its position in your request: `[{"member": 1, "resource_id": 77}]`.
- With `reject_blackouts`, members in a blackout are listed too, marked `"reason": "blackout"`. The code is **`blackout_conflict`** when blackouts are the only clashes, and `booking_conflict` otherwise.
- **422** if a resource isn't yours (`members.N.resource_id`) or two members overlap on the same resource. Back-to-back members on one resource are fine.
- **409 `resource_inactive`** if any resource is deactivated.
- An `Idempotency-Key` works across your whole tenant. A retry with the same members in the same order returns **200** with the stored group.

### The group object

```json
{
  "id": 9, "status": "held", "hold_seconds": 600,
  "expires_at": "2026-12-11T20:40:00+00:00", "cancelled_at": null,
  "idempotency_key": "checkout-77", "lock_version": 1,
  "created_at": "2026-12-11T20:30:00+00:00", "updated_at": "2026-12-11T20:30:00+00:00",
  "members": [ /* full booking objects, each with "group_id": 9 */ ]
}
```

`status` is `held`, `confirmed`, `cancelled` or `expired`, and every member shares it. Fetch the group with `GET /booking-groups/{group}`.

### Confirm, cancel and reschedule

- **Confirm:** `POST /booking-groups/{group}/confirm` confirms every held member at once. It answers like a single confirm: 200, 410 `hold_expired` or 409 `booking_cancelled`.
- **Cancel:** `DELETE /booking-groups/{group}` cancels every member and returns **204**. Their slots free immediately.
- **Reschedule:** `PATCH /booking-groups/{group}` with `If-Match` set to the group's ETag. Send a new time for every member, each exactly once:

  ```json
  {"members": [
    {"booking_id": 7001, "starts_at": "2026-12-18T10:30:00-06:00", "ends_at": "2026-12-18T11:30:00-06:00"},
    {"booking_id": 7002, "starts_at": "2026-12-18T10:30:00-06:00", "ends_at": "2026-12-18T11:30:00-06:00"}
  ]}
  ```

  Every member moves or none does. A member may move into time a sibling is leaving. A clash with another booking returns 409 `booking_conflict` with `conflicts`, and nothing moves. `reject_blackouts` works here too, against the new times.

All three accept `If-Match` with the group's ETag, and every change increases the group's `lock_version`. Members can only change through their group: rescheduling, cancelling or confirming a member as a single booking returns 409 `booking_in_group`. Reading a member as a single booking still works. A held group that expires is cleaned up as a whole, so it never ends up half-booked.

## Booking series

A booking series books the same appointment again and again, such as a standing appointment every other Tuesday. The engine never stores the rule: you turn "every other Tuesday at 10:00 Chicago, 12 times" into explicit times in your own timezone (so daylight-saving changes are handled where the timezone lives) and send the list. Each occurrence becomes an ordinary confirmed booking group, linked to the series.

### Create: POST /booking-series

```json
{
  "mode": "partial",
  "metadata": {"salon_ref": "standing-42"},
  "occurrences": [
    {"members": [
      {"resource_id": 42, "starts_at": "2027-01-05T10:00:00-06:00", "ends_at": "2027-01-05T11:00:00-06:00"},
      {"resource_id": 77, "starts_at": "2027-01-05T10:00:00-06:00", "ends_at": "2027-01-05T10:30:00-06:00"}
    ]},
    {"members": [ /* the next visit */ ]}
  ]
}
```

| Field | Required | Notes |
| --- | --- | --- |
| `occurrences` | yes | 1–52 visits, all within 366 days. Each has `members` exactly like a booking group (1–10) |
| `mode` | no | `partial` (default) books what fits; `all_or_nothing` books every occurrence or none |
| `reject_blackouts` | no | `true` refuses the write if a requested time overlaps a blackout. Default `false` |
| `metadata` | no | Your own flat reference data for the series |

Rules and responses:

- Occurrences are confirmed straight away; series have no holds.
- **201** with the series. In `partial` mode, an occurrence that clashes comes back with `"result": "conflict"` and the members that clashed, and the rest are booked: `{"occurrence": 3, "result": "conflict", "conflicts": [{"member": 0, "resource_id": 42}], "booking_group": null}`.
- **409 `booking_conflict`** when nothing fits (`partial`) or anything clashes (`all_or_nothing`). Nothing is created, and `occurrences` lists every clashing occurrence with its members.
- With `reject_blackouts`, a visit in a blackout counts as a clash, marked `"reason": "blackout"`. The 409 code is `blackout_conflict` when blackouts are the only clashes.
- **422** if a resource isn't yours (`occurrences.N.members.M.resource_id`), or two members anywhere in the series overlap on one resource (that means the expansion is wrong).
- **409 `resource_inactive`** if any resource is deactivated.
- An `Idempotency-Key` works across your tenant. A retry with the same request returns **200** with the stored series, including the occurrences that clashed the first time.

Tip: check `POST /busy` first to show the front desk which visits will clash before booking.

### The series object

```json
{
  "id": 7, "status": "active", "mode": "partial", "metadata": {"salon_ref": "standing-42"},
  "idempotency_key": "standing-42", "lock_version": 1,
  "created_at": "2026-12-12T20:30:00+00:00", "updated_at": "2026-12-12T20:30:00+00:00",
  "occurrences": [
    {"occurrence": 0, "result": "booked", "conflicts": [], "booking_group": { /* the group, with "series_id": 7, "series_occurrence": 0 */ }}
  ]
}
```

`result` is what happened when the series was created; the group's own `status` shows where the visit stands now. `status` is `cancelled` once every booked occurrence is cancelled. Fetch it with `GET /booking-series/{series}`.

### Cancel and change

- **Cancel from a visit on:** `DELETE /booking-series/{series}?from_occurrence=5` cancels occurrence 5 and every later one. Without `from_occurrence`, it cancels every visit that hasn't started, so past visits stay as history. Returns **204**; optional `If-Match` with the series' ETag.
- **One visit:** reschedule or cancel it through its group (`PATCH` or `DELETE /booking-groups/{group}`). It stays in the series.

## Blackouts

A blackout marks time a resource can't be booked for reasons of your own, and it shows up as busy. Blackouts are plain ranges: no recurrence, no editing. Delete one and create another to change it. A blackout refuses bookings only when the request sends `reject_blackouts` (see Bookings).

### Create: POST /resources/{resource}/blackouts

| Field | Required | Notes |
| --- | --- | --- |
| `starts_at`, `ends_at` | yes | Explicit offsets; overnight and multi-day ranges are fine; at most 366 days |
| `note` | no | Up to 255 characters, e.g. `Lunch`, `Vacation` |

It returns **201** with the blackout, and takes an optional `Idempotency-Key` with the same rules as bookings: a retry returns **200** with the same blackout. A deactivated resource returns 409 `resource_inactive`.

```bash
curl -s -X POST $BE_URL/resources/42/blackouts \
  -H "X-API-Key: $BE_KEY" -H "Content-Type: application/json" \
  -H "Idempotency-Key: closed-2026-12-25" \
  -d '{"starts_at":"2026-12-25T00:00:00-06:00","ends_at":"2026-12-26T00:00:00-06:00","note":"Closed"}'
```

For a whole local day, send local midnight to the next local midnight with your own offset, as above. On daylight-saving days that day is 23 or 25 hours long, and the instants you send take care of it.

**Recurring time off** ("every Monday", "lunch 12–1 daily") is your app's job: expand the rule into concrete dates for the next few months and send them with bulk creation (below), using stable keys like `closed-42-2027-01-04` so re-running the job only adds what's new.

### Create many: POST /blackouts/bulk

Send up to 500 blackouts in one call, across any of your resources. Everything is written or nothing is.

```json
{"items": [
  {"resource_id": 42, "starts_at": "2027-01-04T00:00:00-06:00", "ends_at": "2027-01-05T00:00:00-06:00", "note": "Closed Mondays", "idempotency_key": "closed-42-2027-01-04"},
  {"resource_id": 43, "starts_at": "2027-01-04T00:00:00-06:00", "ends_at": "2027-01-05T00:00:00-06:00", "note": "Closed Mondays", "idempotency_key": "closed-43-2027-01-04"}
]}
```

The 200 response lists every item in request order, with counts:

```json
{"created": 1, "replayed": 1, "blackouts": [ /* blackout objects */ ]}
```

- **Replayed** items already existed: same key on that resource, same times and note. Keys are shared with single blackout creation.
- **422 `idempotency_mismatch`** if a key exists with different times or note; `items` lists the offending indices. Nothing is written.
- **422 `validation_failed`** for an invalid item, an unknown resource (`items.N.resource_id`), or the same key twice on one resource.
- **409 `resource_inactive`** if any resource is deactivated.

### List: GET /resources/{resource}/blackouts?from=&to=

Returns blackouts overlapping a required window of at most 366 days, sorted by start time.

### Delete: DELETE /resources/{resource}/blackouts/{blackout}

Returns **204** and removes the blackout for good. Its idempotency key becomes free to reuse.

## Busy time

Busy queries are what you call to build an availability screen. Each one returns live bookings, unexpired holds and blackouts merged into non-overlapping UTC ranges, clipped to your window. Cancelled bookings and expired holds are never included.

### One resource: GET /resources/{resource}/busy?from=&to=

```json
[
  {"starts_at": "2026-12-18T15:00:00+00:00", "ends_at": "2026-12-18T17:00:00+00:00"},
  {"starts_at": "2026-12-18T18:00:00+00:00", "ends_at": "2026-12-18T19:00:00+00:00"}
]
```

Touching ranges merge: a 9–10 booking followed by a 10–11 booking come back as one 9–11 range.

### Many resources: POST /busy

Use this for an "any stylist" view. Send 1–100 resource IDs and a window of at most 366 days:

```json
{"resource_ids": [42, 43, 44], "from": "2026-12-18T00:00:00-06:00", "to": "2026-12-19T00:00:00-06:00"}
```

You get one entry per resource, including empty lists:

```json
{"busy": {"42": [{"starts_at": "...", "ends_at": "..."}], "43": [], "44": []}}
```

It is all or nothing: if any ID is unknown, the whole request returns 422 and `errors.resource_ids` names the unknown IDs.

### Turning busy time into free slots

This happens in your app, because only your app knows the business rules:

1. Build the candidate slots from your rules: opening hours for that local day, the service length, any buffer you want between appointments.
2. Fetch busy ranges for the same window.
3. Drop every candidate that overlaps a busy range. With half-open ranges, a slot overlaps when `slot.start < busy.end` and `busy.start < slot.end`.
4. Show what's left. When the customer picks one, create a booking or a hold. A 409 means someone just took it, so refresh and offer the next slot.

Never treat a busy check as a reservation. The booking request is the only thing that actually claims the time.

## Webhooks

Register a URL and the engine POSTs a signed message to it whenever one of your bookings or booking groups changes, so your app doesn't have to keep asking.

```bash
curl -s -X POST $BASE/api/webhooks -H "X-Api-Key: $API_KEY" -H "Content-Type: application/json" \
  -d '{"url":"https://salon.example.com/hooks/booking-engine","events":["booking.cancelled","booking.hold_expired"]}'
```

The reply includes a `secret` (`whsec_…`), shown only this once. Keep it with your app's other credentials.

**Events:** `booking.created`, `.confirmed`, `.rescheduled`, `.cancelled`, `.hold_expired`, and the same five for `booking_group`, plus `booking_series.created` and `booking_series.cancelled` (one message per series action, with each occurrence's group). Each message is `{"id", "type", "created_at", "data"}`, where `data` holds the booking (or group with its members): ids, status, times and `lock_version`. Metadata isn't included; fetch the booking if you need it.

**Check every message is real.** The `Booking-Engine-Signature` header looks like `t=1797096131,v1=5d41…`. Compute HMAC-SHA256 of `<t>.<raw body>` with your secret; it must equal `v1`, and `t` should be within 5 minutes of now. Compare with a constant-time function such as `hash_equals`.

**Reply with any 2xx within 5 seconds.** Anything else is retried after 1 minute, 5 minutes, 30 minutes, 2, 6 and 12 hours, then marked failed. Redirects aren't followed.

**Expect repeats.** A message can arrive twice; ignore an `id` you've already handled. After a retry, messages can also arrive out of order, so skip one whose `lock_version` is lower than what you have.

**URL rules.** `https` on port 443, a hostname rather than an IP, and every address it points to on the public internet. Private and internal addresses are refused with `422`, and the check is repeated before each send.

| Call | Does |
| --- | --- |
| `GET /webhooks` | List your webhooks (up to 10) |
| `PATCH /webhooks/{id}` | Change `url`, `events`, `description`, or pause with `{"active": false}` |
| `DELETE /webhooks/{id}` | Remove it and its history |
| `POST /webhooks/{id}/test` | Send a `webhook.test` message to that URL |
| `GET /webhooks/{id}/deliveries` | The last 50 deliveries: status, attempts, last HTTP status and error |

## Worked example: a salon checkout

A customer books a 45-minute blow-dry with any available stylist and pays online. Hold the slot during payment so nobody else can take it, and confirm only once payment succeeds.

```mermaid
sequenceDiagram
    participant C as Customer
    participant A as Your app
    participant E as Booking engine
    participant P as Payment provider
    A->>E: POST /busy (every stylist, one day)
    E-->>A: busy ranges
    C->>A: picks 10:00
    A->>E: POST /resources/42/bookings (hold_seconds 600, Idempotency-Key)
    alt 409 booking_conflict
        E-->>A: someone got there first
        A-->>C: another stylist, or refreshed times
    else 201 held
        E-->>A: booking 7001, status held
        A->>P: take payment
        alt payment succeeds
            A->>E: POST .../bookings/7001/confirm
            E-->>A: 200 confirmed (410 if the hold expired first: refund or start again)
        else payment fails or customer leaves
            A->>E: DELETE .../bookings/7001 (slot free at once)
        end
    end
```

Every branch ends with the slot either booked or free again; an abandoned checkout frees itself when the hold expires.

1. **Find free slots.** For the chosen local day, build 45-minute candidates from the salon's opening hours, then fetch busy time for every stylist in one call:

   ```bash
   curl -s -X POST $BE_URL/busy -H "X-API-Key: $BE_KEY" -H "Content-Type: application/json" \
     -d '{"resource_ids":[42,43,44],"from":"2026-12-18T00:00:00-06:00","to":"2026-12-19T00:00:00-06:00"}'
   ```

   A slot is offered if at least one stylist has no busy range overlapping it.
2. **Hold it.** When the customer picks 10:00 and your app assigns stylist 42, hold it for 10 minutes. Use your appointment ID as the key so a double-click or retry can't hold twice:

   ```bash
   curl -s -X POST $BE_URL/resources/42/bookings -H "X-API-Key: $BE_KEY" -H "Content-Type: application/json" \
     -H "Idempotency-Key: appt-1001" \
     -d '{"starts_at":"2026-12-18T10:00:00-06:00","ends_at":"2026-12-18T10:45:00-06:00","hold_seconds":600,"metadata":{"appointment_id":1001}}'
   ```

   On 409 `booking_conflict` someone got there first: try another free stylist for that time, or show the refreshed slots.
3. **Take payment** with your provider, keeping the booking `id` from step 2.
4. **Confirm** as soon as payment succeeds: `POST /resources/42/bookings/7001/confirm`. A 200 means the appointment is booked. A 410 means the hold expired first, so refund or retry from step 1.
5. **If payment fails or the customer leaves,** cancel the hold with `DELETE /resources/42/bookings/7001` to free the slot straight away instead of waiting for it to expire.

Later changes use the same booking: reschedule with `PATCH` and the latest ETag, or cancel with `DELETE`. Keep the booking `id` and `lock_version` on your appointment record.

## Reference

### Endpoints

| Method | Path | Purpose | Success |
| --- | --- | --- | --- |
| GET | `/health` | Service and database check, no key | 200 / 503 |
| GET | `/ping` | Liveness, no key | 204 |
| POST | `/resources` | Register or find a resource | 201 / 200 |
| GET | `/resources/{resource}` | Get a resource | 200 |
| PATCH | `/resources/{resource}` | Deactivate or reactivate | 200 |
| POST | `/resources/{resource}/bookings` | Create a booking or hold | 201 / 200 replay |
| GET | `/resources/{resource}/bookings?from=&to=` | List bookings in a window | 200 |
| GET | `/resources/{resource}/bookings/{booking}` | Get one booking | 200 |
| PATCH | `/resources/{resource}/bookings/{booking}` | Reschedule (If-Match required) | 200 |
| DELETE | `/resources/{resource}/bookings/{booking}` | Cancel | 204 |
| POST | `/resources/{resource}/bookings/{booking}/confirm` | Confirm a hold | 200 |
| POST | `/resources/{resource}/bookings/{booking}/extend` | Extend a hold (If-Match required) | 200 |
| GET | `/bookings/lookup` | Find bookings by idempotency key or metadata pair | 200 |
| POST | `/bookings/search` | Bookings for up to 100 resources in one window | 200 |
| POST | `/booking-groups` | Book several resources, all or nothing | 201 / 200 replay |
| GET | `/booking-groups/{group}` | Get a group and its members | 200 |
| PATCH | `/booking-groups/{group}` | Move every member (If-Match required) | 200 |
| DELETE | `/booking-groups/{group}` | Cancel every member | 204 |
| POST | `/booking-groups/{group}/confirm` | Confirm a held group | 200 |
| POST | `/booking-groups/{group}/extend` | Extend a held group (If-Match required) | 200 |
| POST | `/booking-series` | Book a series of visits, each as a confirmed group | 201 / 200 replay |
| GET | `/booking-series/{series}` | Get a series and its occurrences | 200 |
| DELETE | `/booking-series/{series}` | Cancel visits from a point on (`from_occurrence`) or all upcoming | 204 |
| GET | `/resources/{resource}/blackouts?from=&to=` | List blackouts in a window | 200 |
| POST | `/resources/{resource}/blackouts` | Create a blackout | 201 / 200 replay |
| POST | `/blackouts/bulk` | Up to 500 blackouts across resources, all or nothing | 200 |
| DELETE | `/resources/{resource}/blackouts/{blackout}` | Delete a blackout | 204 |
| GET | `/resources/{resource}/busy?from=&to=` | Merged busy ranges, one resource | 200 |
| POST | `/busy` | Merged busy ranges, up to 100 resources | 200 |

The machine-readable contract is `docs/openapi.yaml` in the repository. Every response in the test suite is checked against it.

### Error codes

| Status | Code | What to do |
| --- | --- | --- |
| 401 | `unauthorized` | Missing, wrong or deactivated API key |
| 404 | `not_found` | ID doesn't exist or isn't yours; don't retry |
| 404 | `route_not_found` | Wrong path or malformed ID |
| 405 | `method_not_allowed` | Wrong HTTP method for that path |
| 409 | `booking_conflict` | Time is taken; refresh availability and offer another slot. For groups, `conflicts` lists every clashing member |
| 409 | `blackout_conflict` | You sent `reject_blackouts` and the time is blacked out; refresh availability and offer another slot |
| 409 | `booking_cancelled` | Booking or group was cancelled; create a new one instead |
| 409 | `booking_in_group` | Booking belongs to a group; change it through `/booking-groups/{group}` |
| 409 | `booking_not_held` | Only holds can be extended; this one is already confirmed |
| 409 | `resource_inactive` | Resource is deactivated; stop offering it |
| 410 | `hold_expired` | Hold timed out before confirm or extend; start checkout again |
| 412 | `precondition_failed` | Booking or group changed since you read it; re-read, then decide |
| 422 | `validation_failed` | Fix the fields listed in `errors` (an extension past the 30-minute hold cap lands here too) |
| 422 | `idempotency_mismatch` | Key reused with a different payload; use a new key or resend the original |
| 428 | `precondition_required` | Add `If-Match` to the reschedule or extend |
| 429 | `too_many_requests` | Wait `Retry-After` seconds |
| 500 | `internal_error` | Safe to retry with the same idempotency key |
| 503 | `database_unavailable` | From `/health` only; the service can't reach its database |
