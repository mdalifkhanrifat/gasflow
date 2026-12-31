<?php

namespace App\Http\Requests\Supply;

use App\Actions\Supply\ManageSupplyReceipts;
use App\Models\Buildings\Building;
use App\Models\Supply\GasSupplyReceipt;
use App\Services\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A gas supply receipt, new or a changed draft (gas_supply.record). A
 * building where the user may not write one, or a receipt that is not their
 * organization's, is not found before anything is validated. The server
 * works out the total; the limits keep it within its column.
 *
 * @phpstan-import-type Purchase from ManageSupplyReceipts
 */
class SaveSupplyReceiptRequest extends FormRequest
{
    private ?Building $managedBuilding = null;

    private ?GasSupplyReceipt $receipt = null;

    public function authorize(): bool
    {
        $this->route('receipt') === null ? $this->building() : $this->receipt();

        return true;
    }

    public function building(): Building
    {
        return $this->managedBuilding ??= Building::allowing('manageSupply', (string) $this->route('building'));
    }

    public function receipt(): GasSupplyReceipt
    {
        return $this->receipt ??= $this->building()->gasSupplyReceipts()
            ->ofVendor(app(TenantContext::class)->organization()?->id)->findOrFail((int) $this->route('receipt'));
    }

    /** @return Purchase */
    public function details(): array
    {
        /** @var Purchase */
        return $this->validated();
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'supply_no' => ['required', 'string', 'max:40'],
            'supplier_name' => ['required', 'string', 'max:160'],
            'supplier_reference' => ['nullable', 'string', 'max:120'],
            'supply_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:'.now($this->building()->timezone)->toDateString()],
            'quantity' => ['required', 'numeric', 'decimal:0,3', 'gt:0', 'max:99999999.999'],
            'unit_cost' => ['required', 'numeric', 'decimal:0,4', 'min:0', 'max:9999.9999'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
