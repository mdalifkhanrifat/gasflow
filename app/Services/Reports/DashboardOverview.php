<?php

namespace App\Services\Reports;

use App\Models\Billing\Invoice;
use App\Models\Buildings\Building;
use App\Models\Metering\Meter;
use App\Models\Organizations\Organization;
use App\Models\Subscriptions\BuildingSubscription;
use App\Models\Subscriptions\SaasInvoice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What the dashboard shows of an organization, only from the buildings where
 * the request's user may read it, and what the platform's staff see without
 * one (Phase 11C).
 *
 * @phpstan-import-type ReportBuilding from MoneyReports
 */
final readonly class DashboardOverview
{
    private const int MONTHS = 12;

    private const int ATTENTION = 8;

    private const int RECENT = 5;

    public function __construct(private MoneyReports $reports) {}

    /** @return array{buildings: int, meters: int} */
    public function places(int $organizationId): array
    {
        $buildings = Building::query()->active()->readableIn($organizationId);

        return [
            'buildings' => (clone $buildings)->count(),
            'meters' => Meter::query()->live()->where('status', 'active')->whereIn('building_id', $buildings->select('buildings.id'))->count(),
        ];
    }

    /**
     * The organization's bills and what came in for them; null for who reads
     * no billing where it bills.
     *
     * @return array{collected: numeric-string, due: numeric-string, overdue: numeric-string, months: list<array{month: string, billed: numeric-string, collected: numeric-string}>, statuses: array<string, int>, recent: list<array<string, mixed>>}|null
     */
    public function money(int $organizationId): ?array
    {
        $ids = array_column($this->reports->buildings($organizationId), 'id');
        if ($ids === []) {
            return null;
        }
        $months = $this->months($organizationId, $ids);
        $owed = $this->reports->arrears($organizationId, $ids)['totals'];

        return [
            'collected' => $months[count($months) - 1]['collected'],
            'due' => $owed['total'],
            'overdue' => bcsub($owed['total'], $owed['not_due'], 2),
            'months' => $months,
            'statuses' => $this->statuses($organizationId, $ids),
            'recent' => $this->recent($organizationId, $ids),
        ];
    }

    /**
     * What waits for somebody, by kind and building: late or unreviewed
     * readings, gas changes to verify, bills to issue, overdue bills, open
     * disputes and refunds asked for. Each where the user reads that page.
     *
     * @return array{total: int, items: list<array{kind: string, count: int, building: array{id: string, name: string}}>}
     */
    public function attention(int $organizationId): array
    {
        $rows = DB::select(<<<'SQL'
            with place as materialized (
              select b.id, b.public_id, b.name, (now() at time zone b.timezone)::date as today,
                     app_current_user_has_permission('reading.view', b.id) as readings,
                     app_current_user_has_permission('gas_supply.view', b.id) as supply,
                     app_current_user_has_permission('billing.view', b.id) as billing
                from buildings b
               where b.is_active and not b.is_deleted and organization_can_access_building(:organization, b.id)
            ), waiting as (
              select 1 as place_in_list, 'overdue' as kind, p.id, count(*) as count
                from place p join invoices i on i.building_id = p.id
               where p.billing and i.gas_vendor_organization_id = :organization and not i.is_deleted
                 and i.billing_mode = 'authorized_meter_billing'
                 and (i.status = 'overdue' or (i.status in ('issued', 'partially_paid') and i.due_at < now()))
               group by p.id
              union all
              select 2, 'readings_late', p.id, count(*) from place p join reading_periods r on r.building_id = p.id
               where p.readings and not r.is_deleted and r.status in ('open', 'collecting') and r.ends_on < p.today group by p.id
              union all
              select 3, 'readings_review', p.id, count(*) from place p join reading_periods r on r.building_id = p.id
               where p.readings and not r.is_deleted and r.status = 'review' group by p.id
              union all
              select 4, 'supply_changes', p.id, count(*) from place p join supply_changes s on s.building_id = p.id
               where p.supply and not s.is_deleted and s.status = 'recorded' group by p.id
              union all
              select 5, 'bills', p.id, count(*) from place p join billing_cycles c on c.building_id = p.id
               where p.billing and c.vendor_organization_id = :organization and not c.is_deleted and c.status in ('draft', 'review', 'approved') group by p.id
              union all
              select 6, 'disputes', p.id, count(*) from place p join billing_disputes d on d.building_id = p.id join invoices i on i.id = d.invoice_id
               where p.billing and i.gas_vendor_organization_id = :organization and not d.is_deleted and d.status in ('open', 'investigating') group by p.id
              union all
              select 7, 'refunds', p.id, count(*) from place p join payments y on y.building_id = p.id join refunds r on r.payment_id = y.id
               where p.billing and y.payee_organization_id = :organization and not r.is_deleted and r.status = 'requested' group by p.id
            )
            select w.kind, w.count, p.public_id, p.name, count(*) over () as total
              from waiting w join place p on p.id = w.id
             order by w.place_in_list, w.count desc, p.name, p.id limit :most
            SQL, ['organization' => $organizationId, 'most' => self::ATTENTION]);

        $items = [];
        $total = 0;
        /** @var object{kind: string, count: int, public_id: string, name: string, total: int} $row */
        foreach ($rows as $row) {
            $total = $row->total;
            $items[] = ['kind' => $row->kind, 'count' => $row->count, 'building' => ['id' => $row->public_id, 'name' => $row->name]];
        }

        return ['total' => $total, 'items' => $items];
    }

    /**
     * The platform's own business (platform.subscription.view).
     *
     * @return array{organizations: int, subscriptions: int, ending: int, unpaid: int}
     */
    public function platform(int $userId): array
    {
        $running = BuildingSubscription::query()->live()->whereIn('status', ['trial', 'active', 'past_due', 'grace']);

        return [
            'organizations' => Organization::query()->listedFor($userId)->count(),
            'subscriptions' => (clone $running)->count(),
            'ending' => $running->where('current_period_end', '<', now()->addDays(30))->count(),
            'unpaid' => SaasInvoice::query()->live()->whereIn('status', ['issued', 'partially_paid', 'overdue'])->count(),
        ];
    }

    /**
     * What was billed and what money came in, less refunds, by month to this
     * one. Read from the ledger, as the cash book.
     *
     * @param  non-empty-list<int>  $buildingIds
     * @return non-empty-list<array{month: string, billed: numeric-string, collected: numeric-string}>
     */
    private function months(int $organizationId, array $buildingIds): array
    {
        $first = CarbonImmutable::now('Asia/Dhaka')->startOfMonth()->subMonthsNoOverflow(self::MONTHS - 1);
        $rows = DB::select(<<<'SQL'
            select to_char(l.journal_date, 'YYYY-MM') as month,
                   coalesce(sum(l.debit - l.credit) filter (where a.purpose = 'receivable' and l.source_type = 'invoice'), 0)::numeric(14,2) as billed,
                   coalesce(sum(l.debit - l.credit) filter (where a.purpose = any (?)), 0)::numeric(14,2) as collected
              from ledger_posted_lines l join financial_accounts a on a.id = l.account_id
             where l.organization_id = ? and l.journal_date >= ? and l.building_id = any (?)
             group by 1
            SQL, ['{'.implode(',', MoneyReports::MONEY).'}', $organizationId, $first->toDateString(), '{'.implode(',', $buildingIds).'}']);
        $held = array_column($rows, null, 'month');
        $months = [];
        for ($index = 0; $index < self::MONTHS; $index++) {
            $month = $first->addMonthsNoOverflow($index)->format('Y-m');
            /** @var object{billed: numeric-string, collected: numeric-string}|null $row */
            $row = $held[$month] ?? null;
            $months[] = ['month' => $month, 'billed' => $row->billed ?? '0.00', 'collected' => $row->collected ?? '0.00'];
        }

        return $months;
    }

    /**
     * How many of its bills are paid, partly paid, still in time or overdue.
     *
     * @param  list<int>  $buildingIds
     * @return array<string, int>
     */
    private function statuses(int $organizationId, array $buildingIds): array
    {
        $counts = ['paid' => 0, 'partially_paid' => 0, 'issued' => 0, 'overdue' => 0];
        foreach ($counts as $status => $none) {
            $counts[$status] = Invoice::query()->billedIn($buildingIds, $organizationId)->shownAs([$status])->count();
        }

        return $counts;
    }

    /**
     * @param  list<int>  $buildingIds
     * @return list<array<string, mixed>>
     */
    private function recent(int $organizationId, array $buildingIds): array
    {
        return array_values(Invoice::query()->billedIn($buildingIds, $organizationId)->whereNotIn('status', ['draft', 'approved', 'void'])
            ->with('building')->orderByDesc('issued_at')->orderByDesc('id')->limit(self::RECENT)->get()
            ->map(fn (Invoice $bill): array => [
                'id' => $bill->public_id, 'number' => $bill->invoice_no, 'customer' => $bill->customer_name_snapshot, 'flat' => $bill->flat_code_snapshot,
                'building' => ['id' => $bill->building?->public_id, 'name' => $bill->building?->name],
                'total' => $bill->total, 'due_at' => $bill->due_at?->toIso8601String(), 'status' => $bill->shownStatus(),
            ])->all());
    }
}
