<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Callers can identify resources by UUIDs, ULIDs or prefixed ids, not only
     * integers. Existing integer ids convert to their decimal text, so stored
     * identities and the (tenant_id, external_type, external_id) uniqueness are
     * preserved; Postgres rebuilds the dependent indexes as part of the ALTER.
     * bookings.external_id is the denormalised copy and changes with it.
     */
    public function up(): void
    {
        foreach (['resources', 'bookings'] as $table) {
            DB::statement("ALTER TABLE {$table} ALTER COLUMN external_id TYPE varchar(255) USING external_id::text");
        }
    }

    /**
     * Fails atomically if any non-numeric id has been stored since; remove or
     * rename those resources (and their bookings) before rolling back.
     */
    public function down(): void
    {
        foreach (['resources', 'bookings'] as $table) {
            DB::statement("ALTER TABLE {$table} ALTER COLUMN external_id TYPE bigint USING external_id::bigint");
        }
    }
};
