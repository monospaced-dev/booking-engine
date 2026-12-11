<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * DELETE becomes a soft cancel: the row stays readable with status
     * 'cancelled' and cancelled_at, and stops blocking time. The exclusion
     * constraint is rebuilt as a partial constraint that ignores cancelled rows,
     * so overlap is still impossible between every booking that is not cancelled.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE bookings ADD COLUMN cancelled_at timestamptz NULL');
        DB::statement('ALTER TABLE bookings DROP CONSTRAINT bookings_hold_state_check');
        DB::statement("ALTER TABLE bookings ADD CONSTRAINT bookings_hold_state_check CHECK (
            (status = 'confirmed' AND expires_at IS NULL AND cancelled_at IS NULL) OR
            (status = 'held' AND expires_at IS NOT NULL AND cancelled_at IS NULL) OR
            (status = 'cancelled' AND expires_at IS NULL AND cancelled_at IS NOT NULL))");
        DB::statement('ALTER TABLE bookings DROP CONSTRAINT bookings_no_overlap');
        DB::statement("ALTER TABLE bookings ADD CONSTRAINT bookings_no_overlap
            EXCLUDE USING gist (resource_id WITH =, during WITH &&) WHERE (status <> 'cancelled')");
        $this->recreateIdempotencyIndex();
    }

    /**
     * Fails atomically while any cancelled booking exists: those rows violate the
     * original state check and may overlap live bookings. Remove them first.
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE bookings DROP CONSTRAINT bookings_no_overlap');
        DB::statement('ALTER TABLE bookings ADD CONSTRAINT bookings_no_overlap
            EXCLUDE USING gist (resource_id WITH =, during WITH &&)');
        $this->recreateIdempotencyIndex();
        DB::statement('ALTER TABLE bookings DROP CONSTRAINT bookings_hold_state_check');
        DB::statement("ALTER TABLE bookings ADD CONSTRAINT bookings_hold_state_check CHECK (
            (status = 'confirmed' AND expires_at IS NULL) OR
            (status = 'held' AND expires_at IS NOT NULL))");
        DB::statement('ALTER TABLE bookings DROP COLUMN cancelled_at');
    }

    /**
     * Postgres checks a row against the table's indexes in creation order. The
     * overlap index has always been older than the idempotency index, so a
     * same-key race fails with 23P01 before 23505 (the order Phase 4's race
     * tests prove). Rebuilding the overlap constraint makes it the newest index;
     * recreating the idempotency index afterwards restores the original order.
     */
    private function recreateIdempotencyIndex(): void
    {
        DB::statement('DROP INDEX bookings_resource_idempotency_key_unique');
        DB::statement('CREATE UNIQUE INDEX bookings_resource_idempotency_key_unique
            ON bookings (resource_id, idempotency_key) WHERE idempotency_key IS NOT NULL');
    }
};
