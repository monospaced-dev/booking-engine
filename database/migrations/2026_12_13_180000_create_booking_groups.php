<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A booking group is a set of bookings on several resources that are created,
     * confirmed, rescheduled and cancelled together. Members stay ordinary rows in
     * bookings, so the overlap constraint, busy queries and lists need no change.
     * No unique or exclusion index is added to bookings, so the order in which
     * Postgres checks those (see the cancellation migration) is unchanged.
     */
    public function up(): void
    {
        Schema::create('booking_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants');
            $table->string('idempotency_key', 128)->nullable();
            $table->integer('hold_seconds')->nullable();
            $table->integer('lock_version')->default(1);
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE booking_groups ADD CONSTRAINT booking_groups_hold_seconds_check CHECK (hold_seconds BETWEEN 60 AND 900)');
        DB::statement('CREATE UNIQUE INDEX booking_groups_tenant_id_idempotency_key_unique
            ON booking_groups (tenant_id, idempotency_key) WHERE idempotency_key IS NOT NULL');

        DB::statement('ALTER TABLE bookings
            ADD COLUMN group_id bigint NULL REFERENCES booking_groups(id),
            ADD COLUMN group_position smallint NULL,
            ADD CONSTRAINT bookings_group_position_check CHECK ((group_id IS NULL) = (group_position IS NULL))');
        DB::statement('CREATE INDEX bookings_group_id_index ON bookings (group_id) WHERE group_id IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE bookings DROP CONSTRAINT bookings_group_position_check, DROP COLUMN group_position, DROP COLUMN group_id');
        Schema::drop('booking_groups');
    }
};
