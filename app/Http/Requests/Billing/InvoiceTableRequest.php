<?php

namespace App\Http\Requests\Billing;

use App\Http\Requests\TableRequest;
use App\Models\Billing\Invoice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;

/**
 * The invoices of a building or a billing cycle (billing.view there, checked
 * by the controller), by flat; found by number, customer, flat or meter.
 * `include=lines` gives each as one alone, to print a month.
 */
class InvoiceTableRequest extends TableRequest
{
    protected array $sortable = [
        'flat' => 'flat_code_snapshot', 'customer' => 'customer_name_snapshot', 'invoice_no' => 'invoice_no',
        'consumption' => 'consumption', 'total' => 'total', 'status' => 'status',
    ];

    protected ?string $defaultSort = 'flat';

    protected array $filterable = ['status' => 'status', 'customer' => 'customer_id'];

    protected array $searchable = ['invoice_no', 'customer_name_snapshot', 'flat_code_snapshot', 'meter_number_snapshot'];

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [...parent::rules(), 'include' => ['nullable', Rule::in(['lines'])]];
    }

    /** By the status it is shown with. */
    protected function applyFilter(Builder $query, string $key, array $values): void
    {
        $key === 'status' ? $query->whereIn('id', Invoice::query()->shownAs($values)->select('id')) : parent::applyFilter($query, $key, $values);
    }
}
