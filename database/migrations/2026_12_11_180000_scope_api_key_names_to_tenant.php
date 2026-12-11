<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Key lifecycle commands select by (tenant, name), so a name must identify
        // exactly one key within its tenant. Refuse with a readable message rather
        // than a bare 23505 if existing data already breaks that.
        $duplicates = DB::table('api_keys')
            ->select('tenant_id', 'name')
            ->groupBy('tenant_id', 'name')
            ->havingRaw('count(*) > 1')
            ->get();
        if ($duplicates->isNotEmpty()) {
            $list = $duplicates->map(fn ($row) => "tenant {$row->tenant_id}: {$row->name}")->implode(', ');
            throw new RuntimeException("Rename duplicate API key names before migrating ({$list}).");
        }

        Schema::table('api_keys', function (Blueprint $table) {
            $table->unique(['tenant_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::table('api_keys', function (Blueprint $table) {
            $table->dropUnique(['tenant_id', 'name']);
        });
    }
};
