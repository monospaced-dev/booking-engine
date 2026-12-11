<?php

namespace App\Http\Controllers;

use App\Models\Resource;
use App\Rules\ExternalId;
use Illuminate\Http\Request;

class ResourceController extends Controller
{
    public function store(Request $request)
    {
        $validated = $request->validate([
            'external_type' => ['required', 'string', 'max:255'],
            'external_id' => ['required', new ExternalId],
        ]);
        $validated['external_id'] = ExternalId::normalize($validated['external_id']);

        // firstOrCreate re-selects the winning identity after a concurrent unique violation.
        $resource = Resource::firstOrCreate(['tenant_id' => $request->attributes->get('tenant_id')] + $validated);

        return response()->json([
            'id' => $resource->id,
            'external_type' => $resource->external_type,
            'external_id' => $resource->external_id,
            'created' => $resource->wasRecentlyCreated,
        ], $resource->wasRecentlyCreated ? 201 : 200);
    }
}
