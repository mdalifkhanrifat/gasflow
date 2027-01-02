<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Posting a bill took 30 ms, most of it planning ledger_entry() under
 * row-level security again for every bill (Phase 9H, design V7.77).
 * settle_ledger() now keeps one plan: its queries look up one source by id, so
 * no value asks for another.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER FUNCTION settle_ledger(TEXT, BIGINT) SET plan_cache_mode = 'force_generic_plan'");
    }

    public function down(): void
    {
        DB::statement('ALTER FUNCTION settle_ledger(TEXT, BIGINT) RESET plan_cache_mode');
    }
};
