<?php

namespace App\Services\Lifecycle\History;

use Illuminate\Database\ConnectionInterface;

/**
 * What a person calls a record of a trail (a meter by its number, a bill by
 * its number and customer) and the building it is in. A new table is a line
 * in QUERIES.
 */
final readonly class RecordNames
{
    /**
     * The name of a record and its building. Read under row-level security: one
     * out of the reader's sight has none.
     */
    public const array QUERIES = [
        'buildings' => 'select x.id::text as key, x.name as label, null as building from buildings x',
        'flats' => 'select x.id::text as key, x.code as label, b.name as building from flats x left join buildings b on b.id = x.building_id',
        'pipeline_zones' => 'select x.id::text as key, x.name as label, b.name as building from pipeline_zones x left join buildings b on b.id = x.building_id',
        'building_ownerships' => 'select x.id::text as key, x.owner_name as label, b.name as building from building_ownerships x left join buildings b on b.id = x.building_id',
        'customers' => 'select x.id::text as key, x.full_name as label, null as building from customers x',
        'flat_occupancies' => "select x.id::text as key, concat_ws(' · ', c.full_name, f.code) as label, b.name as building from flat_occupancies x left join customers c on c.id = x.customer_id left join flats f on f.id = x.flat_id left join buildings b on b.id = f.building_id",
        'meters' => 'select x.id::text as key, x.meter_number as label, b.name as building from meters x left join buildings b on b.id = x.building_id',
        'meter_assignments' => "select x.id::text as key, concat_ws(' · ', m.meter_number, f.code) as label, b.name as building from meter_assignments x left join meters m on m.id = x.meter_id left join flats f on f.id = x.flat_id left join buildings b on b.id = m.building_id",
        'meter_occupancy_assignments' => "select x.id::text as key, concat_ws(' · ', m.meter_number, c.full_name) as label, b.name as building from meter_occupancy_assignments x left join meter_assignments a on a.id = x.meter_assignment_id left join meters m on m.id = a.meter_id left join flat_occupancies o on o.id = x.flat_occupancy_id left join customers c on c.id = o.customer_id left join buildings b on b.id = m.building_id",
        'reading_periods' => "select x.id::text as key, to_char(x.starts_on, 'YYYY-MM') as label, b.name as building from reading_periods x left join buildings b on b.id = x.building_id",
        'meter_readings' => 'select x.id::text as key, m.meter_number as label, b.name as building from meter_readings x left join meters m on m.id = x.meter_id left join buildings b on b.id = x.building_id',
        'meter_reconciliations' => "select x.id::text as key, to_char(r.starts_on, 'YYYY-MM') as label, b.name as building from meter_reconciliations x left join reading_periods r on r.id = x.reading_period_id left join buildings b on b.id = x.building_id",
        'tariff_versions' => 'select x.id::text as key, x.name as label, b.name as building from tariff_versions x left join buildings b on b.id = x.building_id',
        'building_charge_rules' => 'select x.id::text as key, x.name as label, b.name as building from building_charge_rules x left join buildings b on b.id = x.building_id',
        'building_billing_settings' => 'select x.id::text as key, null as label, b.name as building from building_billing_settings x left join buildings b on b.id = x.building_id',
        'building_vendor_assignments' => 'select x.id::text as key, v.name as label, b.name as building from building_vendor_assignments x left join gas_vendor_directory() v on v.id = x.vendor_organization_id left join buildings b on b.id = x.building_id',
        'gas_supply_receipts' => 'select x.id::text as key, x.supply_no as label, b.name as building from gas_supply_receipts x left join buildings b on b.id = x.building_id',
        'supply_changes' => 'select x.id::text as key, x.effective_on::text as label, b.name as building from supply_changes x left join buildings b on b.id = x.building_id',
        'tariff_retro_adjustments' => 'select x.id::text as key, i.invoice_no as label, b.name as building from tariff_retro_adjustments x left join invoice_lines l on l.id = x.original_invoice_line_id left join invoices i on i.id = l.invoice_id left join buildings b on b.id = x.building_id',
        'billing_cycles' => "select x.id::text as key, to_char(x.starts_on, 'YYYY-MM') as label, b.name as building from billing_cycles x left join buildings b on b.id = x.building_id",
        'invoices' => "select x.id::text as key, concat_ws(' · ', x.invoice_no, x.customer_name_snapshot) as label, b.name as building from invoices x left join buildings b on b.id = x.building_id",
        'credit_notes' => "select x.id::text as key, concat_ws(' · ', x.credit_note_no, i.invoice_no) as label, b.name as building from credit_notes x left join invoices i on i.id = x.invoice_id left join buildings b on b.id = i.building_id",
        'billing_disputes' => 'select x.id::text as key, x.dispute_no as label, b.name as building from billing_disputes x left join buildings b on b.id = x.building_id',
        'installation_agreements' => "select x.id::text as key, concat_ws(' · ', x.agreement_no, x.customer_name_snapshot) as label, b.name as building from installation_agreements x left join buildings b on b.id = x.building_id",
        'payments' => 'select x.id::text as key, x.payment_no as label, b.name as building from payments x left join buildings b on b.id = x.building_id',
        'refunds' => "select x.id::text as key, concat_ws(' · ', x.refund_no, p.payment_no) as label, b.name as building from refunds x left join payments p on p.id = x.payment_id left join buildings b on b.id = p.building_id",
        'ledger_closings' => "select x.id::text as key, to_char(x.month, 'YYYY-MM') as label, null as building from ledger_closings x",
        'organization_memberships' => 'select x.id::text as key, u.name as label, null as building from organization_memberships x left join users u on u.id = x.user_id',
        'membership_roles' => "select x.membership_id || ':' || x.role_id as key, concat_ws(' · ', u.name, r.name) as label, null as building from membership_roles x left join organization_memberships m on m.id = x.membership_id left join users u on u.id = m.user_id left join roles r on r.id = x.role_id",
        'building_memberships' => 'select x.id::text as key, u.name as label, b.name as building from building_memberships x left join organization_memberships m on m.id = x.organization_membership_id left join users u on u.id = m.user_id left join buildings b on b.id = x.building_id',
        'building_membership_roles' => "select x.building_membership_id || ':' || x.role_id as key, concat_ws(' · ', u.name, r.name) as label, b.name as building from building_membership_roles x left join building_memberships bm on bm.id = x.building_membership_id left join organization_memberships m on m.id = bm.organization_membership_id left join users u on u.id = m.user_id left join roles r on r.id = x.role_id left join buildings b on b.id = bm.building_id",
        'building_access_grants' => 'select x.id::text as key, v.name as label, b.name as building from building_access_grants x left join gas_vendor_directory() v on v.id = x.grantee_organization_id left join buildings b on b.id = x.building_id',
        'organizations' => 'select x.id::text as key, x.name as label, null as building from organizations x',
        'notification_templates' => 'select x.id::text as key, null as label, null as building from notification_templates x',
        'organization_sms_gateways' => 'select x.id::text as key, null as label, null as building from organization_sms_gateways x',
        'organization_payment_gateways' => 'select x.id::text as key, null as label, null as building from organization_payment_gateways x',
    ];

    public function __construct(private ConnectionInterface $connection) {}

    /**
     * @param  array<string, list<string>>  $keys  record keys by table
     * @return array<string, array<string, array{name: string|null, building: string|null}>>
     */
    public function of(array $keys): array
    {
        $names = [];
        foreach ($keys as $entity => $wanted) {
            $rows = $this->connection->table($entity)->fromRaw('('.self::QUERIES[$entity].') as named')
                ->whereIn('key', array_values(array_unique($wanted)))->get(['key', 'label', 'building']);
            foreach ($rows as $row) {
                /** @var object{key: string, label: string|null, building: string|null} $row */
                $names[$entity][$row->key] = ['name' => $row->label ?: null, 'building' => $row->building];
            }
        }

        return $names;
    }
}
