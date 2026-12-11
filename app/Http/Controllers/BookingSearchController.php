<?php

namespace App\Http\Controllers;

use App\Models\Booking;
use App\Models\Resource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class BookingSearchController extends Controller
{
    /**
     * Bookings for up to 100 resources in one window, grouped by resource in
     * request order (a front desk's "today, every stylist" view). One query.
     */
    public function __invoke(Request $request): JsonResponse
    {
        [$from, $to] = $this->requiredWindow($request, [
            'resource_ids' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'resource_ids.*' => ['required', function ($attribute, $value, $fail) {
                if (! is_int($value)) {
                    $fail('Each resource ID must be an integer.');
                }
            }],
            'include_cancelled' => ['sometimes', 'boolean'],
        ]);

        $tenantId = $request->attributes->get('tenant_id');
        $ids = array_values(array_unique($request->input('resource_ids')));
        $owned = Resource::forTenant($tenantId)->whereIn('id', $ids)->pluck('id')->all();
        $missing = array_values(array_diff($ids, $owned));
        if ($missing !== []) {
            throw ValidationException::withMessages([
                'resource_ids' => 'Unknown resource IDs: '.implode(', ', $missing).'.',
            ]);
        }

        $query = Booking::whereIn('resource_id', $owned)->overlapping($from, $to);
        if ($request->boolean('include_cancelled')) {
            $query->where(fn ($q) => $q->active()->orWhere('status', 'cancelled'));
        } else {
            $query->active();
        }
        $found = $query->orderByRaw('lower(during)')->orderBy('id')->get()->groupBy('resource_id');

        $bookings = [];
        foreach ($ids as $id) {
            $bookings[$id] = $found->get($id, collect())->map(fn (Booking $b) => $b->withRange()->toArray())->values()->all();
        }

        return response()->json(['bookings' => (object) $bookings]);
    }
}
