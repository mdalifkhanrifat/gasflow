<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The history page reads the trail of one organization, the latest first
 * (Phase 11D, design V7.87). Measured before: without an index each page
 * read and sorted every entry of the organization. On the partitioned parent,
 * so later months have it too.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE INDEX idx_data_change_logs_organization ON data_change_logs(organization_id, changed_at DESC, id DESC)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX idx_data_change_logs_organization');
    }
};
