<?php

namespace App\Models\Ledger;

use App\Services\Ledger\Books;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * One side of a posted journal (view ledger_posted_lines). Only read: the
 * database posts by itself (V7.76).
 *
 * @property int $id
 * @property int $organization_id
 * @property numeric-string $debit
 * @property numeric-string $credit
 * @property Carbon $journal_date
 * @property string $kind with sources(), as all the next: the source type of the entry, or of what it reverses
 * @property bool $reversed it takes an earlier entry back
 * @property string|null $number of the bill, credit note, payment or refund
 * @property string|null $customer_name as the bill, or the customer's latest one, names them
 * @property string|null $building_name null when the reader may not see it any more
 * @property string|null $building_key
 * @property string|null $invoice_key
 * @property string|null $payment_key
 */
class PostedLine extends Model
{
    protected $table = 'ledger_posted_lines';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['journal_date' => 'date', 'reversed' => 'boolean'];
    }

    /**
     * Those of a ready-made account of the organization in a month.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function inAccount(Builder $query, int $organizationId, string $purpose, string $month): void
    {
        [$from, $until] = Books::days($month);
        $query->join('financial_accounts as a', 'a.id', '=', 'ledger_posted_lines.account_id')
            ->where('ledger_posted_lines.organization_id', $organizationId)->where('a.purpose', $purpose)
            ->where('ledger_posted_lines.journal_date', '>=', $from)->where('ledger_posted_lines.journal_date', '<', $until);
    }

    /**
     * With what each was written for.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function sources(Builder $query): void
    {
        $query->join('financial_transactions as t', 't.journal_id', '=', 'ledger_posted_lines.journal_id')
            ->leftJoin('financial_journals as o', fn ($join) => $join->on('o.id', '=', 'ledger_posted_lines.source_id')->where('ledger_posted_lines.source_type', 'journal_reversal'))
            ->leftJoin('invoices as i', 'i.id', '=', 't.invoice_id')
            ->leftJoin('payments as p', 'p.id', '=', 't.payment_id')
            ->leftJoin('buildings as b', 'b.id', '=', 't.building_id')
            ->addSelect(['ledger_posted_lines.*', 'b.name as building_name', 'b.public_id as building_key', 'i.public_id as invoice_key', 'p.public_id as payment_key',
                DB::raw('coalesce(o.source_type, ledger_posted_lines.source_type) as kind'), DB::raw('o.id is not null as reversed')])
            ->selectRaw(<<<'SQL'
                case coalesce(o.source_type, ledger_posted_lines.source_type)
                  when 'credit_note' then (select n.credit_note_no from credit_notes n where n.id = coalesce(o.source_id, ledger_posted_lines.source_id))
                  when 'refund' then (select r.refund_no from refunds r where r.id = coalesce(o.source_id, ledger_posted_lines.source_id))
                  else coalesce(p.payment_no, i.invoice_no) end as number
                SQL)
            ->selectRaw(<<<'SQL'
                coalesce(i.customer_name_snapshot,
                         (select x.customer_name_snapshot from invoices x where x.customer_id = t.customer_id and x.building_id = t.building_id order by x.id desc limit 1),
                         (select x.customer_name_snapshot from installation_agreements x where x.customer_id = t.customer_id and x.building_id = t.building_id order by x.id desc limit 1)) as customer_name
                SQL);
    }
}
