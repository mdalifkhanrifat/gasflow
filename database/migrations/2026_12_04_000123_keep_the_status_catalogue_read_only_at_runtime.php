<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The status catalogue (status_definitions and status_transitions) is read
 * at runtime and changed only by a migration (owner decision D73-1, design
 * V7.36; design 01 §12.1: state-machine transition guards are not dynamic
 * configuration). Measured before: any signed-in request could add the step
 * invoices void -> paid, or make an active building unavailable.
 *
 * A new status or workflow step is still data: a migration adds it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            REVOKE INSERT, UPDATE, DELETE, TRUNCATE ON status_definitions, status_transitions
              FROM gasflow_app, gasflow_maintenance;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            GRANT INSERT, UPDATE, DELETE ON status_definitions, status_transitions
              TO gasflow_app, gasflow_maintenance;
            SQL);
    }
};
