<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A gas vendor bills the occupants of a building itself, but row-level
 * security keeps customers to the organization that wrote them, so it could
 * not put a name on its bills (Phase 8B-2, design V7.63).
 *
 * billed_customers(building, from, to) is an integrity lookup (D59): the
 * names of those whose meters were handed over to them on days the current
 * organization supplied the building, for who holds billing.manage there.
 * Nothing else of a customer is given: no phone, email or address.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION billed_customers(p_building_id BIGINT, p_from DATE, p_to DATE)
            RETURNS TABLE(meter_occupancy_assignment_id BIGINT, customer_id BIGINT, full_name TEXT) LANGUAGE sql STABLE AS $$
              SELECT h.id, c.id, c.full_name::TEXT
                FROM meter_assignments a
                JOIN meter_occupancy_assignments h ON h.meter_assignment_id = a.id AND h.status <> 'cancelled' AND NOT h.is_deleted
                JOIN flat_occupancies o ON o.id = h.flat_occupancy_id
                JOIN customers c ON c.id = o.customer_id
               WHERE a.building_id = p_building_id AND h.valid_from <= p_to AND COALESCE(h.valid_to, 'infinity') >= p_from
                 AND EXISTS (
                   SELECT 1 FROM building_vendor_assignments v
                    WHERE v.building_id = p_building_id AND v.vendor_organization_id = app_current_organization_id()
                      AND v.assignment_type = 'gas_vendor' AND v.status IN ('active', 'ended') AND NOT v.is_deleted
                      AND v.valid_from <= LEAST(p_to, h.valid_to) AND COALESCE(v.valid_to, 'infinity') >= GREATEST(p_from, h.valid_from))
                 AND 'billing.manage' IN (SELECT app_current_user_permissions(p_building_id))
            $$;
            REVOKE EXECUTE ON FUNCTION billed_customers(BIGINT, DATE, DATE) FROM PUBLIC, gasflow_maintenance;
            GRANT EXECUTE ON FUNCTION billed_customers(BIGINT, DATE, DATE) TO gasflow_app;
            SELECT adopt_integrity_lookup('billed_customers(bigint, date, date)');
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP FUNCTION IF EXISTS billed_customers(BIGINT, DATE, DATE)');
    }
};
