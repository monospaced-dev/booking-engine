<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Indexes for GET /bookings/lookup. Neither is unique or an exclusion
     * index, so the order in which Postgres checks overlap and idempotency on
     * insert (see the cancellation migration) is unchanged.
     * - metadata @> '{"key": value}' uses the GIN index (jsonb_path_ops).
     * - a key lookup across the tenant's resources uses the plain key index;
     *   the existing unique index leads with resource_id, so it can't serve it.
     */
    public function up(): void
    {
        DB::statement('CREATE INDEX bookings_metadata_path_ops_index ON bookings USING gin (metadata jsonb_path_ops)');
        DB::statement('CREATE INDEX bookings_idempotency_key_index ON bookings (idempotency_key) WHERE idempotency_key IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX bookings_idempotency_key_index');
        DB::statement('DROP INDEX bookings_metadata_path_ops_index');
    }
};
