<?php

namespace App\Http\Controllers;

use App\Models\WebhookEndpoint;
use App\Webhooks\UrlGuard;
use App\Webhooks\WebhookOutbox;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Webhook endpoints a tenant registers: where to send events, and which ones.
 * Every route is scoped to the API key's tenant through the {webhook} binding.
 */
class WebhookController extends Controller
{
    public const DELIVERY_LIMIT = 50;

    public function __construct(private UrlGuard $guard) {}

    public function index(Request $request): JsonResponse
    {
        $endpoints = WebhookEndpoint::where('tenant_id', $request->attributes->get('tenant_id'))->orderBy('id')->get();

        return response()->json(['webhooks' => $endpoints->map->toApi()->values()]);
    }

    /** The signing secret is in this response only; it can't be read again. */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->rules(required: true));
        $tenantId = $request->attributes->get('tenant_id');

        return DB::transaction(function () use ($validated, $tenantId) {
            // Serialise creates per tenant so the limit can't be raced past.
            DB::selectOne('SELECT id FROM tenants WHERE id = ? FOR UPDATE', [$tenantId]);
            if (WebhookEndpoint::where('tenant_id', $tenantId)->count() >= config('webhooks.max_endpoints_per_tenant')) {
                throw ValidationException::withMessages(['url' => 'A tenant may register at most '.config('webhooks.max_endpoints_per_tenant').' webhooks.']);
            }
            $secret = WebhookEndpoint::newSecret();
            $endpoint = WebhookEndpoint::create([
                'tenant_id' => $tenantId,
                'url' => $validated['url'],
                'events' => array_values($validated['events']),
                'description' => $validated['description'] ?? null,
                'secret' => $secret,
            ]);

            return response()->json($endpoint->refresh()->toApi() + ['secret' => $secret], 201);
        });
    }

    public function show(WebhookEndpoint $webhook): JsonResponse
    {
        return response()->json($webhook->toApi());
    }

    public function update(Request $request, WebhookEndpoint $webhook): JsonResponse
    {
        $validated = $request->validate($this->rules(required: false) + ['active' => ['sometimes', 'boolean']]);
        if (array_key_exists('url', $validated)) {
            $webhook->url = $validated['url'];
        }
        if (array_key_exists('events', $validated)) {
            $webhook->events = array_values($validated['events']);
        }
        if (array_key_exists('description', $validated)) {
            $webhook->description = $validated['description'];
        }
        if (array_key_exists('active', $validated)) {
            $webhook->disabled_at = $validated['active'] ? null : ($webhook->disabled_at ?? now());
        }
        $webhook->save();

        return response()->json($webhook->refresh()->toApi());
    }

    /** Removes the endpoint and its delivery history. Undelivered events are dropped. */
    public function destroy(WebhookEndpoint $webhook): Response
    {
        $webhook->delete();

        return response()->noContent();
    }

    /** Queue a webhook.test event to this endpoint only, to check the receiver end to end. */
    public function test(WebhookEndpoint $webhook): JsonResponse
    {
        if ($webhook->disabled_at !== null) {
            return response()->json(['message' => 'This webhook is disabled.', 'code' => 'webhook_disabled'], 409);
        }

        return response()->json(['event_id' => WebhookOutbox::test($webhook->tenant_id, $webhook->id)], 202);
    }

    /** The most recent deliveries to this endpoint, newest first, for troubleshooting. */
    public function deliveries(WebhookEndpoint $webhook): JsonResponse
    {
        $rows = DB::table('webhook_deliveries as d')->join('webhook_events as e', 'e.id', '=', 'd.event_id')
            ->where('d.endpoint_id', $webhook->id)->orderByDesc('d.id')->limit(self::DELIVERY_LIMIT)
            ->get(['d.id', 'e.uuid as event_id', 'e.type as event_type', 'd.status', 'd.attempts', 'd.next_attempt_at',
                'd.last_attempt_at', 'd.last_status_code', 'd.last_error', 'd.delivered_at', 'd.created_at']);
        $time = fn ($value) => $value === null ? null : now()->parse($value)->utc()->toIso8601String();

        return response()->json(['deliveries' => $rows->map(fn ($row) => [
            'id' => (int) $row->id,
            'event_id' => $row->event_id,
            'event_type' => $row->event_type,
            'status' => $row->status,
            'attempts' => (int) $row->attempts,
            'next_attempt_at' => $time($row->next_attempt_at),
            'last_attempt_at' => $time($row->last_attempt_at),
            'last_status_code' => $row->last_status_code === null ? null : (int) $row->last_status_code,
            'last_error' => $row->last_error,
            'delivered_at' => $time($row->delivered_at),
            'created_at' => $time($row->created_at),
        ])->values()]);
    }

    private function rules(bool $required): array
    {
        $presence = $required ? 'required' : 'sometimes';

        return [
            'url' => [$presence, 'string', 'max:2048', function ($attribute, $value, $fail) {
                if (is_string($value) && ($problem = $this->guard->problem($value)) !== null) {
                    $fail($problem);
                }
            }],
            'events' => [$presence, 'array', 'list', 'min:1'],
            'events.*' => ['string', 'distinct', Rule::in(WebhookOutbox::EVENTS)],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }
}
