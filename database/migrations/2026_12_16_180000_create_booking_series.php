<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A booking series links booking groups that a client created together, one
     * group per occurrence (a standing appointment, for example). The engine
     * stores no recurrence rule: the client expands its rule into explicit
     * instants, so occurrences stay ordinary bookings under the overlap
     * constraint. outcome keeps the per-occurrence result of the create call,
     * including occurrences that conflicted and so have no rows, so a retry
     * with the same Idempotency-Key gets the same answer.
     */
    public function up(): void
    {
        Schema::create('booking_series', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants');
            $table->string('idempotency_key', 128)->nullable();
            $table->char('request_hash', 64);
            $table->string('mode', 16);
            $table->jsonb('metadata')->default('{}');
            $table->jsonb('outcome');
            $table->integer('lock_version')->default(1);
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE booking_series ADD CONSTRAINT booking_series_mode_check CHECK (mode IN ('partial', 'all_or_nothing'))");
        DB::statement('CREATE UNIQUE INDEX booking_series_tenant_id_idempotency_key_unique
            ON booking_series (tenant_id, idempotency_key) WHERE idempotency_key IS NOT NULL');

        DB::statement('ALTER TABLE booking_groups
            ADD COLUMN series_id bigint NULL REFERENCES booking_series(id),
            ADD COLUMN series_occurrence smallint NULL,
            ADD CONSTRAINT booking_groups_series_occurrence_check CHECK ((series_id IS NULL) = (series_occurrence IS NULL))');
        DB::statement('CREATE UNIQUE INDEX booking_groups_series_id_occurrence_unique
            ON booking_groups (series_id, series_occurrence) WHERE series_id IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX booking_groups_series_id_occurrence_unique');
        DB::statement('ALTER TABLE booking_groups DROP CONSTRAINT booking_groups_series_occurrence_check,
            DROP COLUMN series_occurrence, DROP COLUMN series_id');
        Schema::drop('booking_series');
    }
};
