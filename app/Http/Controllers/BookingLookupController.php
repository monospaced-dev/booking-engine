<?php

namespace App\Http\Controllers;

use App\Models\Booking;
use App\Models\Resource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class BookingLookupController extends Controller
{
    public const LIMIT = 100;

    /**
     * Find bookings by the caller's own reference, for reconciling after a
     * timeout or tracing an appointment: by idempotency key (a single booking's
     * key, or the key of the group a booking belongs to) or by one metadata
     * key/value pair. Tenant-scoped; newest first; cancelled bookings included,
     * expired holds left out.
     */
    public function __invoke(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'idempotency_key' => ['required_without:metadata_key', 'prohibits:metadata_key', 'string', 'regex:/^[A-Za-z0-9_-]{1,128}$/D'],
            'metadata_key' => ['required_without:idempotency_key', 'required_with:metadata_value', 'string', 'regex:/^[A-Za-z0-9_]{1,40}$/D'],
            'metadata_value' => ['required_with:metadata_key', 'string', 'max:500'],
            'resource_id' => ['sometimes', 'integer', 'min:1'],
        ]);
        $tenantId = $request->attributes->get('tenant_id');

        $resources = Resource::forTenant($tenantId)->select('id');
        if (isset($validated['resource_id'])) {
            if (! Resource::forTenant($tenantId)->whereKey($validated['resource_id'])->exists()) {
                throw ValidationException::withMessages(['resource_id' => 'Unknown resource.']);
            }
            $resources->whereKey($validated['resource_id']);
        }

        $query = Booking::whereIn('resource_id', $resources)->replayable();
        if (isset($validated['idempotency_key'])) {
            $key = $validated['idempotency_key'];
            $query->where(fn ($q) => $q->where('idempotency_key', $key)->orWhereIn('group_id',
                fn ($groups) => $groups->select('id')->from('booking_groups')
                    ->where('tenant_id', $tenantId)->where('idempotency_key', $key)));
        } else {
            // Metadata values are stored as strings or integers; "1001" in a
            // query string matches either form.
            $value = $validated['metadata_value'];
            $query->where(function ($q) use ($validated, $value) {
                $q->whereRaw('metadata @> ?::jsonb', [json_encode([$validated['metadata_key'] => $value])]);
                if (preg_match('/^-?[1-9][0-9]{0,17}$|^0$/D', $value)) {
                    $q->orWhereRaw('metadata @> ?::jsonb', [json_encode([$validated['metadata_key'] => (int) $value])]);
                }
            });
        }

        $found = $query->orderByDesc('created_at')->orderByDesc('id')->limit(self::LIMIT + 1)->get();

        return response()->json([
            'bookings' => $found->take(self::LIMIT)->map(fn (Booking $b) => $b->withRange()->toArray())->values(),
            'has_more' => $found->count() > self::LIMIT,
        ]);
    }
}
