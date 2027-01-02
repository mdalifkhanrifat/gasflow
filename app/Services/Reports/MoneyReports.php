<?php

namespace App\Services\Reports;

use App\Models\Billing\BillingSetting;
use App\Models\Ledger\PostedLine;
use App\Services\Ledger\Books;
use Illuminate\Support\Facades\DB;

/**
 * Reports on what an organization collects and is owed, in the buildings
 * where the request's user holds billing.view: a role in the organization
 * counts in all of them, a building role in its own (owner, 2027-01-02).
 *
 * @phpstan-type ReportBuilding object{id: int, public_id: string|null, name: string|null}
 * @phpstan-type Ages array{not_due: numeric-string, days_30: numeric-string, days_60: numeric-string, days_90: numeric-string, older: numeric-string, total: numeric-string}
 */
final class MoneyReports
{
    /** The accounts that hold money (ledger_chart()). */
    public const array MONEY = ['cash', 'bank', 'wallet', 'other_money'];

    private const array AGES = ['not_due', 'days_30', 'days_60', 'days_90', 'older', 'total'];

    /**
     * Where the organization ever billed or received anything; without a name
     * when it may not read the building any more.
     *
     * @return list<ReportBuilding>
     */
    public function buildings(int $organizationId): array
    {
        /** @var list<ReportBuilding> */
        return DB::select(<<<'SQL'
            -- Materialized: permission is asked once a building, not once a ledger line.
            with x as materialized (select distinct building_id as id from financial_journal_lines where organization_id = ?)
            select x.id, b.public_id, b.name
              from x
              left join buildings b on b.id = x.id
             where app_current_user_has_permission('billing.view', x.id)
             order by b.name, x.id
            SQL, [$organizationId]);
    }

    /**
     * What came into and went out of a money account in a month, the earliest
     * first, with the balance after each. Read from the ledger, so that it
     * agrees with the trial balance.
     *
     * @param  value-of<self::MONEY>  $account
     * @param  list<int>  $buildingIds
     * @return array{opening: numeric-string, in: numeric-string, out: numeric-string, closing: numeric-string, entries: list<array{line: PostedLine, balance: numeric-string}>}
     */
    public function cashBook(int $organizationId, string $account, string $month, array $buildingIds): array
    {
        /** @var numeric-string $opening */
        $opening = DB::scalar(<<<'SQL'
            select coalesce(sum(l.debit - l.credit), 0)::numeric(14,2)
              from ledger_posted_lines l join financial_accounts a on a.id = l.account_id
             where l.organization_id = ? and a.purpose = ? and l.journal_date < ? and l.building_id = any (?)
            SQL, [$organizationId, $account, Books::days($month)[0], self::ids($buildingIds)]);
        $book = ['opening' => $opening, 'in' => '0.00', 'out' => '0.00', 'closing' => $opening, 'entries' => []];
        $lines = PostedLine::query()->inAccount($organizationId, $account, $month)->sources()
            ->whereIn('ledger_posted_lines.building_id', $buildingIds)
            ->orderBy('ledger_posted_lines.journal_date')->orderBy('ledger_posted_lines.id')->get();
        foreach ($lines as $line) {
            $book['in'] = bcadd($book['in'], $line->debit, 2);
            $book['out'] = bcadd($book['out'], $line->credit, 2);
            $book['closing'] = bcadd($book['closing'], bcsub($line->debit, $line->credit, 2), 2);
            $book['entries'][] = ['line' => $line, 'balance' => $book['closing']];
        }

        return $book;
    }

    /**
     * What each customer owes today by the days since the due day of the bill
     * (owner, 2027-01-02: to 30, 60, 90 and more), the most first. Together
     * it is the receivable account of the ledger.
     *
     * @param  list<int>  $buildingIds
     * @return array{customers: list<array{id: int, name: string, flat: string|null, building: array{id: string, name: string}, bills: int, ages: Ages}>, totals: Ages}
     */
    public function arrears(int $organizationId, array $buildingIds): array
    {
        $rows = DB::select(<<<'SQL'
            select i.customer_id, b.public_id as building_key, b.name as building_name, count(*) as bills,
                   (array_agg(i.customer_name_snapshot order by i.id desc))[1] as name,
                   (array_agg(i.flat_code_snapshot order by i.id desc))[1] as flat,
                   coalesce(sum(d.due) filter (where a.days <= 0), 0)::numeric(14,2) as not_due,
                   coalesce(sum(d.due) filter (where a.days between 1 and 30), 0)::numeric(14,2) as days_30,
                   coalesce(sum(d.due) filter (where a.days between 31 and 60), 0)::numeric(14,2) as days_60,
                   coalesce(sum(d.due) filter (where a.days between 61 and 90), 0)::numeric(14,2) as days_90,
                   coalesce(sum(d.due) filter (where a.days > 90), 0)::numeric(14,2) as older,
                   sum(d.due)::numeric(14,2) as total
              from invoices i
              join buildings b on b.id = i.building_id
             cross join lateral invoice_balance(i.id) d
             cross join lateral (select (now() at time zone b.timezone)::date - (i.due_at at time zone b.timezone)::date as days) a
             where i.gas_vendor_organization_id = ? and i.billing_mode = ? and not i.is_deleted
               and i.status in ('issued', 'partially_paid', 'overdue') and d.due > 0 and i.building_id = any (?)
             group by i.customer_id, b.id, b.public_id, b.name
             order by total desc, name, i.customer_id, b.id
            SQL, [$organizationId, BillingSetting::VENDOR_BILLING, self::ids($buildingIds)]);

        $totals = array_fill_keys(self::AGES, '0.00');
        $customers = [];
        /** @var object{customer_id: int, building_key: string, building_name: string, bills: int, name: string, flat: string|null, not_due: numeric-string, days_30: numeric-string, days_60: numeric-string, days_90: numeric-string, older: numeric-string, total: numeric-string} $row */
        foreach ($rows as $row) {
            $ages = ['not_due' => $row->not_due, 'days_30' => $row->days_30, 'days_60' => $row->days_60, 'days_90' => $row->days_90, 'older' => $row->older, 'total' => $row->total];
            foreach (self::AGES as $age) {
                $totals[$age] = bcadd($totals[$age], $ages[$age], 2);
            }
            $customers[] = ['id' => $row->customer_id, 'name' => $row->name, 'flat' => $row->flat,
                'building' => ['id' => $row->building_key, 'name' => $row->building_name], 'bills' => $row->bills, 'ages' => $ages];
        }

        return ['customers' => $customers, 'totals' => $totals];
    }

    /** @param  list<int>  $buildingIds */
    private static function ids(array $buildingIds): string
    {
        return '{'.implode(',', $buildingIds).'}';
    }
}
