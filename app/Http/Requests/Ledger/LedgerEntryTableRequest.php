<?php

namespace App\Http\Requests\Ledger;

use App\Http\Requests\TableRequest;
use Illuminate\Support\Facades\Gate;

/**
 * The entries of an account in a month, the latest first; found by the number
 * of the bill or payment and by customer.
 */
class LedgerEntryTableRequest extends TableRequest
{
    protected array $sortable = ['day' => 'ledger_posted_lines.journal_date', 'debit' => 'ledger_posted_lines.debit', 'credit' => 'ledger_posted_lines.credit'];

    protected ?string $defaultSort = '-day';

    protected array $searchable = ['i.invoice_no', 'p.payment_no', 'i.customer_name_snapshot'];

    public function authorize(): bool
    {
        return Gate::allows('ledger.close');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [...parent::rules(), 'month' => ['required', 'date_format:Y-m']];
    }
}
