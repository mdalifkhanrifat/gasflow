<?php

namespace App\Services\Ledger;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The books of an organization by month (V7.75, V7.76): what each ready-made
 * account held, and which months are closed. Amounts are debit less credit,
 * so the accounts of a month add up to zero. A month is written "YYYY-MM".
 *
 * @phpstan-type Account array{purpose: string, code: string, opening: numeric-string, debit: numeric-string, credit: numeric-string, closing: numeric-string}
 */
final class Books
{
    /** @return array{string, string} the first day of the month, and of the next one */
    public static function days(string $month): array
    {
        $from = CarbonImmutable::parse("{$month}-01");

        return [$from->toDateString(), $from->addMonth()->toDateString()];
    }

    /**
     * Every ready-made account, also those without an entry.
     *
     * @return list<Account>
     */
    public function accounts(int $organizationId, string $month): array
    {
        [$from, $until] = self::days($month);
        /** @var list<object{purpose: string, code: string, opening: numeric-string, debit: numeric-string, credit: numeric-string, closing: numeric-string}> $rows */
        $rows = DB::select(<<<'SQL'
            select c.purpose, c.code,
                   coalesce(sum(l.debit - l.credit) filter (where l.journal_date < ?), 0)::numeric(14,2) as opening,
                   coalesce(sum(l.debit) filter (where l.journal_date >= ?), 0)::numeric(14,2) as debit,
                   coalesce(sum(l.credit) filter (where l.journal_date >= ?), 0)::numeric(14,2) as credit,
                   coalesce(sum(l.debit - l.credit), 0)::numeric(14,2) as closing
              from ledger_chart() c
              left join financial_accounts a on a.purpose = c.purpose and a.organization_id = ?
              left join ledger_posted_lines l on l.account_id = a.id and l.journal_date < ?
             group by c.purpose, c.code order by c.code
            SQL, [$from, $from, $from, $organizationId, $until]);

        return array_map(fn (object $row): array => [
            'purpose' => $row->purpose, 'code' => $row->code, 'opening' => $row->opening, 'debit' => $row->debit, 'credit' => $row->credit, 'closing' => $row->closing,
        ], $rows);
    }

    /**
     * From the first entry to this month, the latest first; empty without an entry.
     *
     * @return list<string>
     */
    public function months(int $organizationId): array
    {
        /** @var object{first: string|null, last: string|null} $range */
        $range = DB::selectOne("select to_char(min(journal_date), 'YYYY-MM') as first, to_char(greatest(max(journal_date), current_date), 'YYYY-MM') as last
            from financial_journals where organization_id = ? and status = 'posted' and not is_deleted", [$organizationId]);
        $months = [];
        for ($month = $range->last; $range->first !== null && $month !== null && $month >= $range->first; $month = CarbonImmutable::parse("{$month}-01")->subMonth()->format('Y-m')) {
            $months[] = $month;
        }

        return $months;
    }

    public function closedUntil(int $organizationId): ?string
    {
        /** @var string|null $month */
        $month = DB::scalar("select to_char(max(month), 'YYYY-MM') from ledger_closings where organization_id = ? and not is_deleted", [$organizationId]);

        return $month;
    }

    /** The next month to close once it is over; null when there is none yet. */
    public function closable(int $organizationId): ?string
    {
        $closed = $this->closedUntil($organizationId);
        $months = $this->months($organizationId);
        $next = $closed === null ? end($months) : CarbonImmutable::parse("{$closed}-01")->addMonth()->format('Y-m');

        // The database counts the days in UTC.
        return $next !== false && self::days($next)[1] <= CarbonImmutable::now('UTC')->toDateString() ? $next : null;
    }

    /** How many entries are missing; a month is not closed while any is. */
    public function gaps(int $organizationId): int
    {
        return (int) DB::scalar('select count(*) from ledger_gaps(?)', [$organizationId]);
    }
}
