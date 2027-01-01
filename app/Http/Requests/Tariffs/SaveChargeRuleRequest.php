<?php

namespace App\Http\Requests\Tariffs;

use App\Actions\Tariffs\ManageChargeRules;
use App\Models\Buildings\Building;
use App\Models\Tariffs\ChargeRule;
use App\Services\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * What is added to the gas bills, new or a changed draft (tariff.manage); found
 * as a rate is (SaveTariffRequest). A percentage is of the gas charge.
 *
 * @phpstan-import-type Charge from ManageChargeRules
 */
class SaveChargeRuleRequest extends FormRequest
{
    private ?Building $managedBuilding = null;

    private ?ChargeRule $charge = null;

    public function authorize(): bool
    {
        $this->route('charge') === null ? $this->building() : $this->charge();

        return true;
    }

    public function building(): Building
    {
        return $this->managedBuilding ??= Building::allowing('manageTariffs', (string) $this->route('building'));
    }

    public function charge(): ChargeRule
    {
        return $this->charge ??= $this->building()->chargeRules()
            ->ofOrganization(app(TenantContext::class)->organization()?->id)->findOrFail((int) $this->route('charge'));
    }

    /** @return Charge */
    public function details(): array
    {
        /** @var Charge */
        return $this->validated();
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'charge_code' => ['required', 'string', 'regex:/^[A-Z0-9][A-Z0-9_-]{1,29}$/'],
            'name' => ['required', 'string', 'max:150'],
            'calculation_type' => ['required', Rule::in(ChargeRule::CALCULATIONS)],
            'amount' => ['required', 'numeric', 'decimal:0,4', 'gt:0', $this->input('calculation_type') === 'percentage' ? 'max:100' : 'max:9999999.9999'],
            'effective_from' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before:2100-01-01'],
            'effective_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from', 'before:2100-01-01'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('charge_code'))) {
            $this->merge(['charge_code' => mb_strtoupper(trim($this->input('charge_code')))]);
        }
    }
}
