<?php

namespace App\Http\Controllers;

use App\Models\Resource;
use App\Rules\ExternalId;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ResourceController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'external_type' => ['required', 'string', 'max:255'],
            'external_id' => ['required', new ExternalId],
        ]);
        $validated['external_id'] = ExternalId::normalize($validated['external_id']);

        // firstOrCreate re-selects the winning identity after a concurrent unique violation.
        // Finding a deactivated resource returns it as-is; it is never reactivated here.
        $resource = Resource::firstOrCreate(['tenant_id' => $request->attributes->get('tenant_id')] + $validated);

        return response()->json(
            $resource->toApi() + ['created' => $resource->wasRecentlyCreated],
            $resource->wasRecentlyCreated ? 201 : 200,
        );
    }

    public function show(Resource $resource): JsonResponse
    {
        return response()->json($resource->toApi());
    }

    /**
     * Deactivate (active=false) or reactivate (active=true). Repeating either is a
     * no-op that keeps the original deactivated_at. Deactivation refuses new busy
     * time but keeps every booking and blackout readable and cancellable.
     */
    public function update(Request $request, Resource $resource): JsonResponse
    {
        $validated = $request->validate(['active' => ['required', 'boolean']]);

        $row = DB::selectOne('UPDATE resources
            SET deactivated_at = CASE WHEN ?::boolean THEN NULL ELSE COALESCE(deactivated_at, clock_timestamp()) END,
                updated_at = clock_timestamp()
            WHERE id = ? RETURNING *', [(bool) $validated['active'], $resource->id]);

        return response()->json((new Resource)->newFromBuilder((array) $row)->toApi());
    }
}
