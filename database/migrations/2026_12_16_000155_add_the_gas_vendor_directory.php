<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The gas vendors a building can be assigned to (design V7.48): row-level
 * security shows an organization only itself, so this integrity lookup
 * names every gas_vendor organization that is not deleted (id, public id,
 * name, whether it is active) to a signed-in request. It gives nothing
 * else of them: no members, buildings or records.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION gas_vendor_directory()
            RETURNS TABLE (id BIGINT, public_id TEXT, name TEXT, is_active BOOLEAN)
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp AS $$
              SELECT o.id, o.public_id::TEXT, o.name::TEXT, o.is_active
                FROM organizations o
               WHERE o.organization_type = 'gas_vendor' AND NOT o.is_deleted
                 AND app_current_user_id() IS NOT NULL
            $$;
            REVOKE EXECUTE ON FUNCTION gas_vendor_directory() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION gas_vendor_directory() TO gasflow_app;
            SELECT adopt_integrity_lookup('gas_vendor_directory()');
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP FUNCTION IF EXISTS gas_vendor_directory()');
    }
};
