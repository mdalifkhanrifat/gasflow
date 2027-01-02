<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Whose gas a building burns (design V7.86; owner, 2027-01-02): the owner of
 * a building buys from one company after another, and the customer's bill
 * says which. Before, only the purchase receipt named the company.
 *
 * - supply_changes.supplier_name: the company of the gas since that day;
 *   empty when it stays the one before. Frozen with the rest once verified.
 * - gas_suppliers_between(): the companies that supplied under a vendor
 *   assignment in some days, each from its first day among them. A bill
 *   keeps the answer with its line, in calculation_snapshot.
 */
return new class extends Migration
{
    private const array FROZEN = ['building_id', 'vendor_organization_id', 'building_vendor_assignment_id', 'tariff_version_id',
        'changed_at', 'effective_on', 'reason', 'evidence_attachment_id', 'recorded_by', 'verified_by', 'verified_at', 'notes'];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE supply_changes ADD COLUMN supplier_name VARCHAR(160)
              CONSTRAINT ck_supply_changes_supplier_name CHECK (btrim(supplier_name) <> '');

            CREATE OR REPLACE FUNCTION gas_suppliers_between(p_vendor_assignment_id BIGINT, p_from DATE, p_to DATE)
            RETURNS JSONB LANGUAGE sql STABLE AS $$
              WITH named AS (
                SELECT c.supplier_name, c.effective_on FROM supply_changes c
                 WHERE c.building_vendor_assignment_id = p_vendor_assignment_id AND c.status = 'verified' AND NOT c.is_deleted
                   AND c.supplier_name IS NOT NULL AND c.effective_on <= p_to
              ), within AS (
                SELECT n.supplier_name, greatest(n.effective_on, p_from) AS starts,
                       lag(n.supplier_name) OVER (ORDER BY n.effective_on) AS earlier
                  FROM named n
                 WHERE n.effective_on >= COALESCE((SELECT max(b.effective_on) FROM named b WHERE b.effective_on <= p_from), p_from)
              )
              SELECT COALESCE(jsonb_agg(jsonb_build_object('name', w.supplier_name, 'from', w.starts) ORDER BY w.starts), '[]')
                FROM within w WHERE w.earlier IS DISTINCT FROM w.supplier_name
            $$;
            SQL);
        LifecycleSchema::freezeColumns('supply_changes', [...self::FROZEN, 'supplier_name'], editableStatuses: ['recorded']);
    }

    public function down(): void
    {
        LifecycleSchema::freezeColumns('supply_changes', self::FROZEN, editableStatuses: ['recorded']);
        DB::unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS gas_suppliers_between(BIGINT, DATE, DATE);
            ALTER TABLE supply_changes DROP COLUMN supplier_name;
            SQL);
    }
};
