<?php

namespace App\Services\Billing;

use App\Models\Billing\BillingSetting;
use App\Models\Buildings\Building;
use App\Models\Metering\MeterAssignment;
use App\Models\Metering\ReadingPeriod;
use App\Models\Organizations\Organization;
use App\Models\Tariffs\TariffVersion;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * What a gas vendor bills in a building for the cycle that a reading period
 * closes, without writing anything: the preview shows it and CalculateBills
 * writes it, so both always agree. PostgreSQL works out every number, from
 * the same functions that check an invoice later: the use
 * (billable_meter_use()), its price (billed_charge_segments()) and the
 * charges in force on the last day of each bill. A month in which a meter was
 * not read is billed with the next one at its own rates, by the vendors of
 * its own days, also by one that has left since (V7.70). Who left before the cycle's
 * last day pays for their gas, but no fixed charge (owner, 2027-01-01). A
 * price difference that waits for the customer's next bill is on it (V7.65),
 * and so is every installment of the vendor's active agreements with the
 * customer in the flat that is due by the bill's last day (V7.68), also when
 * nothing was used.
 *
 * Meters that get no bill are listed with a reason:
 * - building_meter: of the building itself, in no flat;
 * - empty_flat: nobody lived there; not_linked: somebody did, without a handover;
 * - not_read, no_closing_reading: nobody knows what was used;
 * - no_rate, other_unit: a day has no rate, or one for another unit;
 * - not_supplied: another vendor supplied all of its days;
 * - nothing_used: and no charge either.
 *
 * @phpstan-type Unbilled array{meter_number: string, flat: string|null, reason: string, consumption: string|null}
 */
final readonly class MonthlyBills
{
    /**
     * @param  'period_not_approved'|'no_schedule'|'billing_off'|'other_days'|'not_supplied'|null  $blocker
     * @param  list<Bill>  $bills
     * @param  list<Unbilled>  $unbilled
     */
    private function __construct(
        public ?string $blocker,
        public ?string $startsOn = null,
        public ?string $endsOn = null,
        public ?string $dueOn = null,
        public ?int $settingId = null,
        public string $total = '0.00',
        public array $bills = [],
        public array $unbilled = [],
    ) {}

    public static function of(Building $building, ReadingPeriod $period, Organization $vendor): self
    {
        if (! in_array($period->status, ReadingPeriod::SETTLED, true)) {
            return new self('period_not_approved');
        }

        /** @var object{starts_on: string, ends_on: string|null, due_on: string|null, id: int, frequency: string, split_method: string}|null $cycle */
        $cycle = DB::selectOne(<<<'SQL'
            select b.starts_on, b.ends_on, b.ends_on + s.due_after_days as due_on, s.id, s.frequency, s.split_method
              from billing_period_bounds(?, ?, ?) b join building_billing_settings s on s.id = b.billing_setting_id
            SQL, [$building->id, BillingSetting::VENDOR_BILLING, $period->ends_on->toDateString()]);
        $blocker = match (true) {
            $cycle === null => 'no_schedule',
            $cycle->ends_on === null => 'billing_off',
            $cycle->ends_on !== $period->ends_on->toDateString(), $cycle->starts_on > $period->starts_on->toDateString() => 'other_days',
            ! DB::scalar('select vendor_has_days_to_bill(?, ?, ?, ?)', [$vendor->id, $building->id, $cycle->starts_on, $cycle->ends_on]) => 'not_supplied',
            default => null,
        };
        if ($cycle === null || $blocker !== null) {
            return new self($blocker, $cycle?->starts_on, $cycle?->ends_on);
        }

        // One that left in a month before is told only about the meters it still bills.
        $supplies = (bool) DB::scalar('select organization_supplied_building(?, ?, ?, ?)', [$vendor->id, $building->id, $cycle->starts_on, $cycle->ends_on]);
        $uses = collect(self::rows($building, $vendor, $cycle))->groupBy('place');
        $bills = [];
        $unbilled = [];
        $total = '0.00';
        foreach ($uses as $rows) {
            $first = $rows->first();
            $reason = $first->reason ?? match (true) {
                $first->segment_no === null => 'not_supplied',
                (float) $first->total === 0.0 => 'nothing_used',
                default => null,
            };
            if ($reason === null) {
                $bills[] = self::bill($first, array_values($rows->all()), $vendor);
                $total = $first->total_of_all;
            } elseif (($supplies || $first->supplied) && ($first->meter_occupancy_assignment_id !== null || (float) $first->used > 0)) {
                $unbilled[] = ['meter_number' => $first->meter_number, 'flat' => $first->flat_code, 'reason' => $reason, 'consumption' => $first->used];
            }
        }

        return new self(null, $cycle->starts_on, $cycle->ends_on, $cycle->due_on, $cycle->id, $total, $bills, [...$unbilled, ...($supplies ? self::unread($period) : [])]);
    }

    /**
     * One row per line of each bill; a use without a bill has one row.
     *
     * @param  object{starts_on: string, ends_on: string|null, split_method: string}  $cycle
     * @return list<stdClass>
     */
    private static function rows(Building $building, Organization $vendor, object $cycle): array
    {
        return array_values(DB::select(<<<'SQL'
            with asked as (
              select :building::bigint as building_id, :vendor::bigint as vendor_id, :starts_on::date as starts_on, :ends_on::date as ends_on,
                     :tariff::text as tariff_code, :split::text as split_method, :mode::text as billing_mode
            ), measured as materialized (
              select u.*, h.valid_to as left_on, greatest(h.valid_from, asked.starts_on) as month_from,
                     greatest(h.valid_from, meter_used_since(u.meter_id, u.previous_reading, greatest(h.valid_from, asked.starts_on), u.last_day)) as used_since
                from asked
                cross join lateral billable_meter_use(asked.building_id, asked.starts_on, asked.ends_on) u
                left join meter_occupancy_assignments h on h.id = u.meter_occupancy_assignment_id
            ), used as materialized (
              -- first_day: of the gas lines, before the month (month_from) for a meter not read at its start.
              select row_number() over () as id, u.meter_id, u.meter_assignment_id, u.meter_occupancy_assignment_id, u.meter_reading_id, u.last_day as used_until,
                     u.previous_reading::numeric(20,6) as previous_reading, u.current_reading::numeric(20,6) as current_reading, u.consumption::numeric(20,6) as used,
                     m.meter_number, m.meter_factor, m.measurement_unit, a.flat_id, f.code as flat_code, who.customer_id, who.full_name,
                     u.month_from, u.used_since, gas_billed_from(asked.building_id, asked.tariff_code, u.used_since, u.month_from) as first_day,
                     least(u.left_on, asked.ends_on) as last_day
                from asked
                cross join measured u
                join meters m on m.id = u.meter_id
                join meter_assignments a on a.id = u.meter_assignment_id
                left join flats f on f.id = a.flat_id
                left join billed_customers((select building_id from asked), (select least(min(m.used_since), (select starts_on from asked)) from measured m), (select ends_on from asked)) who
                  on who.meter_occupancy_assignment_id = u.meter_occupancy_assignment_id
            ), rated as materialized (
              -- Whether every day has a rate, asked once for all who share the same days.
              select days.first_day, days.last_day, bool_or(r.tariff_version_id is null) as gap, array_agg(distinct r.unit::text) as units
                from asked cross join (select distinct first_day, last_day from used where meter_occupancy_assignment_id is not null) days
                cross join lateral tariff_rate_segments(asked.building_id, asked.tariff_code, null, days.first_day, days.last_day) r
               group by days.first_day, days.last_day
            ), sorted as materialized (
              select u.*, case
                       when u.flat_id is null then 'building_meter'
                       when u.meter_occupancy_assignment_id is null and exists (
                         select 1 from flat_occupancies o where o.flat_id = u.flat_id and o.status <> 'cancelled' and not o.is_deleted
                            and u.used_until between o.valid_from and coalesce(o.valid_to, 'infinity')) then 'not_linked'
                       when u.meter_occupancy_assignment_id is null then 'empty_flat'
                       when rated.gap then 'no_rate'
                       when rated.units <> array[u.measurement_unit::text] then 'other_unit'
                     end as reason
                from used u left join rated on rated.first_day = u.first_day and rated.last_day = u.last_day
            ), priced as materialized (
              select s.id, s.meter_id, c.*
                from asked cross join sorted s
                cross join lateral billed_charge_segments(asked.building_id, asked.tariff_code, null, s.first_day, s.last_day, s.used, s.measurement_unit, s.meter_id,
                                                           s.used_since, s.month_from, asked.split_method) c
               where s.reason is null
            ), shares as (
              -- Each vendor of the days bills its own part; the place is the same whoever asks.
              select p.id, p.building_vendor_assignment_id, p.vendor_organization_id, row_number() over (partition by p.id order by min(p.segment_from)) as segment_no,
                     sum(p.quantity) as quantity, sum(p.amount) as gas, max(p.segment_to) as last_day
                from priced p group by p.id, p.building_vendor_assignment_id, p.vendor_organization_id
            ), own as (
              select shares.* from asked join shares on shares.vendor_organization_id = asked.vendor_id
            ), lines as (
              select p.id, p.building_vendor_assignment_id, 1 as part, p.segment_from::text as sort, 'gas_charge' as line_type, t.name as description,
                     p.quantity, p.unit::text as unit, p.rate as unit_rate, p.amount as line_total,
                     jsonb_strip_nulls(jsonb_build_object('suppliers', nullif(gas_suppliers_between(p.building_vendor_assignment_id, p.segment_from, p.segment_to), '[]'))) as calculation_snapshot,
                     p.tariff_version_id, t.tariff_code, t.version_no, p.segment_from, p.segment_to, p.split_method, null::bigint as adjusts_invoice_line_id
                from priced p join tariff_versions t on t.id = p.tariff_version_id
              union all
              select o.id, o.building_vendor_assignment_id, 2, r.charge_code, 'service_charge', r.name, x.quantity, x.unit, x.unit_rate, round(x.quantity * x.unit_rate, 2),
                     jsonb_build_object('charge_rule_id', r.id, 'charge_code', r.charge_code, 'calculation_type', r.calculation_type, 'amount', r.amount::text),
                     null, null, null, null, null, null, null
                from asked
                join own o on true
                join sorted s on s.id = o.id
                join building_charge_rules r on r.building_id = asked.building_id and r.organization_id = asked.vendor_id and r.billing_mode = asked.billing_mode
                 and r.status = 'active' and not r.is_deleted and o.last_day between r.effective_from and coalesce(r.effective_to, 'infinity')
                 and (r.calculation_type <> 'fixed_per_invoice' or o.last_day = asked.ends_on)
                cross join lateral (
                  select case when r.calculation_type = 'per_unit' then o.quantity else 1 end as quantity,
                         case when r.calculation_type = 'per_unit' then s.measurement_unit::text end as unit,
                         case when r.calculation_type = 'percentage' then round(o.gas * r.amount / 100, 2) else r.amount end as unit_rate) x
               where round(x.quantity * x.unit_rate, 2) <> 0
              union all
              select o.id, o.building_vendor_assignment_id, 3, o.pending_id::text, 'retro_adjustment', t.name, 1, null, o.amount, o.amount,
                     jsonb_build_object('retro_adjustment_id', o.pending_id, 'invoice_no', o.invoice_no, 'from', o.segment_from, 'to', o.segment_to,
                                        'gas', o.difference::text, 'charges', o.charge_difference::text),
                     o.tariff_version_id, null, null, null, null, null, o.original_invoice_line_id
                from (
                  -- On one bill of the same customer in the flat, the one that ends last.
                  select distinct on (d.id) own.id, own.building_vendor_assignment_id, d.id as pending_id, d.difference + d.charge_difference as amount, d.difference,
                         d.charge_difference, d.segment_from, d.segment_to, d.tariff_version_id, d.original_invoice_line_id, billed.invoice_no
                    from asked
                    join tariff_retro_adjustments d on d.building_id = asked.building_id and d.status = 'pending'
                    join invoice_lines corrected on corrected.id = d.original_invoice_line_id
                    join invoices billed on billed.id = corrected.invoice_id and billed.billing_mode = asked.billing_mode
                    join sorted s on s.flat_id = billed.flat_id and s.customer_id = billed.customer_id
                    join own on own.id = s.id and own.building_vendor_assignment_id = billed.building_vendor_assignment_id
                   where not exists (select 1 from invoice_lines l join invoices i on i.id = l.invoice_id
                                      where l.id = d.adjustment_invoice_line_id and i.status <> 'void')
                   order by d.id, own.last_day desc, own.id desc) o
                join tariff_versions t on t.id = o.tariff_version_id
              union all
              select o.id, o.building_vendor_assignment_id, 4, o.due_date::text || '/' || lpad(o.installment_id::text, 19, '0'), 'installation_emi', o.description, 1, null, o.amount, o.amount,
                     jsonb_build_object('installment_id', o.installment_id, 'agreement_no', o.agreement_no, 'installment_no', o.installment_no,
                                        'installment_count', o.installment_count, 'due_on', o.due_date),
                     null, null, null, null, null, null, null
                from (
                  -- As a difference, on the bill that ends last; who left owes the later ones directly.
                  select distinct on (d.id) own.id, own.building_vendor_assignment_id, d.id as installment_id, d.installment_no, d.due_date, d.amount,
                         a.agreement_no, a.installment_count, left(a.description, 255) as description
                    from asked
                    join installation_agreements a on a.building_id = asked.building_id and a.organization_id = asked.vendor_id and a.status = 'active' and not a.is_deleted
                    join installation_installments d on d.installation_agreement_id = a.id and d.status = 'scheduled' and not d.is_deleted
                    join sorted s on s.flat_id = a.flat_id and s.customer_id = a.customer_id
                    join own on own.id = s.id and own.last_day >= d.due_date
                   where not exists (select 1 from invoice_lines l join invoices i on i.id = l.invoice_id
                                      where l.id = d.invoice_line_id and i.status <> 'void')
                   order by d.id, own.last_day desc, own.id desc) o
            )
            select s.id || '/' || coalesce(own.segment_no, 0) as place, s.reason, s.used,
                   organization_supplied_building((select vendor_id from asked), (select building_id from asked), s.first_day, s.last_day) as supplied, s.meter_number, s.meter_factor::numeric(14,6) as meter_factor, s.measurement_unit,
                   s.flat_id, s.flat_code, s.customer_id, s.full_name, s.meter_assignment_id, s.meter_occupancy_assignment_id, s.meter_reading_id,
                   s.previous_reading, s.current_reading, own.building_vendor_assignment_id, own.segment_no::int as segment_no, own.quantity::numeric(20,6) as consumption,
                   l.line_type, l.description, l.quantity::numeric(20,6) as quantity, l.unit, l.unit_rate::numeric(16,6) as unit_rate, l.line_total::numeric(14,2) as line_total,
                   l.calculation_snapshot::text as calculation_snapshot, l.tariff_version_id, l.tariff_code, l.version_no, l.segment_from, l.segment_to, l.split_method, l.adjusts_invoice_line_id,
                   (sum(l.line_total) over (partition by s.id, own.segment_no))::numeric(14,2) as total, (sum(l.line_total) over ())::numeric(14,2) as total_of_all
              from sorted s
              left join own on own.id = s.id
              left join lines l on l.id = own.id and l.building_vendor_assignment_id = own.building_vendor_assignment_id
             order by s.flat_code, s.meter_number, s.first_day, own.segment_no, l.part, l.sort
            SQL, [
            'building' => $building->id, 'vendor' => $vendor->id, 'starts_on' => $cycle->starts_on, 'ends_on' => $cycle->ends_on,
            'tariff' => TariffVersion::CODE, 'split' => $cycle->split_method, 'mode' => BillingSetting::VENDOR_BILLING,
        ]));
    }

    /** @param  list<stdClass>  $rows  one for each line, the first included */
    private static function bill(stdClass $row, array $rows, Organization $vendor): Bill
    {
        // One rate is the invoice's own; several are on its lines only.
        $gas = array_values(array_filter($rows, fn (stdClass $line): bool => $line->line_type === 'gas_charge'));
        $rate = count($gas) === 1 ? $gas[0] : null;

        return new Bill([
            'flat_id' => $row->flat_id, 'customer_id' => $row->customer_id,
            'meter_assignment_id' => $row->meter_assignment_id, 'meter_occupancy_assignment_id' => $row->meter_occupancy_assignment_id,
            'meter_reading_id' => $row->meter_reading_id, 'segment_no' => $row->segment_no,
            'gas_vendor_organization_id' => $vendor->id, 'building_vendor_assignment_id' => $row->building_vendor_assignment_id,
            'gas_vendor_name_snapshot' => $vendor->name, 'customer_name_snapshot' => $row->full_name,
            'flat_code_snapshot' => $row->flat_code, 'meter_number_snapshot' => $row->meter_number,
            'unit_snapshot' => $row->measurement_unit, 'meter_factor_snapshot' => $row->meter_factor,
            'previous_reading' => $row->previous_reading, 'current_reading' => $row->current_reading, 'consumption' => $row->consumption,
            'tariff_version_id' => $rate?->tariff_version_id, 'tariff_code_snapshot' => $rate?->tariff_code,
            'tariff_version_snapshot' => $rate?->version_no, 'tariff_rate_snapshot' => $rate?->unit_rate,
            'subtotal' => $row->total, 'total' => $row->total,
        ], array_map(self::line(...), $rows));
    }

    /** @return array<string, int|string|null> */
    private static function line(stdClass $row): array
    {
        return [
            'line_type' => $row->line_type, 'description' => $row->description, 'quantity' => $row->quantity, 'unit' => $row->unit,
            'unit_rate' => $row->unit_rate, 'line_total' => $row->line_total, 'calculation_snapshot' => $row->calculation_snapshot,
            'tariff_version_id' => $row->tariff_version_id, 'segment_from' => $row->segment_from, 'segment_to' => $row->segment_to,
            'split_method' => $row->split_method, 'adjusts_invoice_line_id' => $row->adjusts_invoice_line_id,
        ];
    }

    /**
     * Meters of the period whose use nobody knows.
     *
     * @return list<Unbilled>
     */
    private static function unread(ReadingPeriod $period): array
    {
        $missing = $period->placements()->where('meter_assignments.reading_state', 'missing')->orderBy('meter_assignments.meter_number')->get()
            ->map(fn (MeterAssignment $placement): array => self::unknown($placement->meter_number, $placement->flat_code, 'not_read'));
        $ended = $period->endedPlacements()->with(['meter', 'flat'])->orderBy('id')->get()
            ->map(fn (MeterAssignment $placement): array => self::unknown((string) $placement->meter?->meter_number, $placement->flat?->code, 'no_closing_reading'));

        return [...$missing->values()->all(), ...$ended->values()->all()];
    }

    /** @return Unbilled */
    private static function unknown(string $meterNumber, ?string $flat, string $reason): array
    {
        return ['meter_number' => $meterNumber, 'flat' => $flat, 'reason' => $reason, 'consumption' => null];
    }
}
