<?php

namespace App\Services\Billing;

use App\Models\Billing\Invoice;
use App\Models\Buildings\Building;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * What back-dated rates change on the issued bills of a building (Phase
 * 8C-3). PostgreSQL works the amounts out (issued_price_differences()); this
 * names the bill and what settling would do:
 * - next_bill: more, on the next bill of that customer in the flat;
 * - tenant_left: more, but no bill follows: it is waived (owner, 2027-01-01);
 * - credit: less, by a credit note on the bill itself;
 * - above_due: less than is still due on the bill; it waits for refunds
 *   (Phase 9).
 */
final class PriceDifferences
{
    /** Whether the same vendor bills the customer in the flat again after the last month whose bills are approved. */
    private const string STAYS = <<<'SQL'
        exists (select 1 from meter_occupancy_assignments h
                  join flat_occupancies o on o.id = h.flat_occupancy_id
                  join building_vendor_assignments a on a.id = i.building_vendor_assignment_id
                 where o.flat_id = i.flat_id and o.customer_id = i.customer_id and h.is_billing_responsible
                   and h.status <> 'cancelled' and not h.is_deleted
                   and least(coalesce(h.valid_to, 'infinity'), coalesce(a.valid_to, 'infinity'))
                       > (select max(c.ends_on) from billing_cycles c where c.building_id = i.building_id and c.billing_mode = i.billing_mode
                             and c.vendor_organization_id = i.gas_vendor_organization_id
                             and c.status in ('approved', 'issued', 'locked')))
        SQL;

    /**
     * Nobody has decided about these yet.
     *
     * @param  Builder<Invoice>  $invoices  those the reader may see
     * @return Collection<int, stdClass>
     */
    public function open(Building $building, Builder $invoices): Collection
    {
        return $this->named($invoices, <<<'SQL'
            select null::bigint as id, 'open' as status, d.*, d.difference + d.charge_difference as amount, null::text as on_invoice
              from issued_price_differences(?) d
            SQL, [$building->id]);
    }

    /**
     * Those that go on the next bill, until it is issued.
     *
     * @param  Builder<Invoice>  $invoices  those the reader may see
     * @return Collection<int, stdClass>
     */
    public function waiting(Building $building, Builder $invoices): Collection
    {
        return $this->named($invoices, <<<'SQL'
            select p.id, p.status::text as status, p.original_invoice_line_id as invoice_line_id, l.invoice_id, p.tariff_version_id, p.segment_from, p.segment_to,
                   p.quantity, p.billed_amount, p.recalculated_amount, p.difference, p.charge_difference, p.difference + p.charge_difference as amount,
                   (select n.invoice_no from invoice_lines x join invoices n on n.id = x.invoice_id
                     where x.id = p.adjustment_invoice_line_id and n.status <> 'void')::text as on_invoice
              from tariff_retro_adjustments p join invoice_lines l on l.id = p.original_invoice_line_id
             where p.building_id = ? and p.status = 'pending'
            SQL, [$building->id]);
    }

    /**
     * @param  Builder<Invoice>  $invoices
     * @param  list<int>  $bindings
     * @return Collection<int, stdClass>
     */
    private function named(Builder $invoices, string $differences, array $bindings): Collection
    {
        $own = $invoices->select('id')->toBase();
        $stays = self::STAYS;

        return collect(DB::select(<<<SQL
            with found as materialized ({$differences})
            select x.*, case when x.amount > 0 then case when x.stays or x.on_invoice is not null then 'next_bill' else 'tenant_left' end
                             when x.status = 'open' and (x.invoice_status = 'written_off' or x.due < -x.amount) then 'above_due'
                             else 'credit' end as outcome
              from (select f.*, i.public_id, i.invoice_no, i.customer_name_snapshot, i.flat_code_snapshot, i.status as invoice_status, i.currency,
                           (select b.due from invoice_balance(i.id) b) as due, l.unit, l.unit_rate as billed_rate, t.rate as new_rate, {$stays} as stays
                      from found f
                      join invoices i on i.id = f.invoice_id
                      join invoice_lines l on l.id = f.invoice_line_id
                      join tariff_versions t on t.id = f.tariff_version_id
                     where i.id in ({$own->toSql()})) x
             order by x.segment_from, x.flat_code_snapshot, x.invoice_line_id, x.id
            SQL, [...$bindings, ...$own->getBindings()]));
    }
}
