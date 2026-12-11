<?php

namespace App\Console\Commands\Concerns;

use App\Models\ApiKey;
use App\Models\Tenant;

trait ResolvesApiKey
{
    /**
     * Find the key named by --name inside the tenant named by --tenant.
     * Key names are unique per tenant, never globally, so both are required.
     * Writes the error and returns null when the key cannot be identified.
     */
    protected function resolveApiKey(): ?ApiKey
    {
        $name = $this->option('name');
        $tenantName = $this->option('tenant');
        if (! $name || ! $tenantName) {
            $this->error('Please specify both --name and --tenant.');

            return null;
        }

        $tenant = Tenant::where('name', $tenantName)->first();
        $key = $tenant === null ? null : ApiKey::where('tenant_id', $tenant->id)->where('name', $name)->first();
        if ($key === null) {
            $this->error("No API key named {$name} exists for tenant {$tenantName}.");
        }

        return $key;
    }
}
