<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A customer finds their own bills with the meter number on a bill and their
 * registered mobile number, together (design V7.84; owner, 2027-01-02: the
 * meter number alone is written on the meter for everyone to read).
 *
 * customer_bill_accounts(meter number, phone): the customer, building and
 * billing organization of each account that matches both; the visitor is
 * nobody, so it is an integrity lookup. Whether the plan has the customer
 * portal is asked in that organization, as elsewhere.
 * It looks at issued bills, so who lived there before or after is another
 * customer and not in it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION customer_bill_accounts(p_meter_number TEXT, p_phone TEXT)
            RETURNS TABLE (customer_id BIGINT, building_id BIGINT, organization_id BIGINT) LANGUAGE sql STABLE AS $$
              SELECT DISTINCT i.customer_id, i.building_id, i.gas_vendor_organization_id
                FROM customers c
                JOIN invoices i ON i.customer_id = c.id
               WHERE c.phone = p_phone AND NOT c.is_deleted
                 AND i.billing_mode = 'authorized_meter_billing' AND i.status NOT IN ('draft', 'approved', 'void') AND NOT i.is_deleted
                 AND EXISTS (SELECT 1 FROM invoices m WHERE m.customer_id = i.customer_id AND m.building_id = i.building_id
                               AND m.status NOT IN ('draft', 'approved', 'void') AND NOT m.is_deleted
                               AND upper(m.meter_number_snapshot) = upper(p_meter_number))
               ORDER BY 2, 3
            $$;
            REVOKE EXECUTE ON FUNCTION customer_bill_accounts(TEXT, TEXT) FROM PUBLIC, gasflow_maintenance;
            GRANT EXECUTE ON FUNCTION customer_bill_accounts(TEXT, TEXT) TO gasflow_app;
            SELECT adopt_integrity_lookup('customer_bill_accounts(text, text)');
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP FUNCTION customer_bill_accounts(TEXT, TEXT)');
    }
};
