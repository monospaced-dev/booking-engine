<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * A deactivated resource keeps its history and stays readable, but refuses
     * new busy time. NULL means active, so existing rows need no backfill and
     * the previous application keeps working against this schema.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE resources ADD COLUMN deactivated_at timestamptz NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE resources DROP COLUMN deactivated_at');
    }
};
