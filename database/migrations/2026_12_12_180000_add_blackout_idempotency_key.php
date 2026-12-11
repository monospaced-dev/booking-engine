<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Same contract as bookings: a key identifies one logical POST per resource.
     * The partial unique index is the race guard; NULL keys stay unconstrained.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE blackouts ADD COLUMN idempotency_key varchar(128) NULL');
        DB::statement('CREATE UNIQUE INDEX blackouts_resource_id_idempotency_key_unique
            ON blackouts (resource_id, idempotency_key) WHERE idempotency_key IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX blackouts_resource_id_idempotency_key_unique');
        DB::statement('ALTER TABLE blackouts DROP COLUMN idempotency_key');
    }
};
