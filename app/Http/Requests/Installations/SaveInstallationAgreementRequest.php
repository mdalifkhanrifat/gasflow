<?php

namespace App\Http\Requests\Installations;

use App\Actions\Installations\ManageInstallationAgreements;
use App\Models\Buildings\Building;
use App\Models\Installations\InstallationAgreement;
use App\Models\Organizations\Organization;
use App\Services\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * An installation agreement, new or a changed draft (billing.manage in its
 * building, as the vendor that collects it). What was paid down is left out
 * of the amount. Its customer is who lives in the flat on the first due day.
 *
 * @phpstan-import-type Terms from ManageInstallationAgreements
 */
class SaveInstallationAgreementRequest extends FormRequest
{
    private ?Building $managedBuilding = null;

    private ?InstallationAgreement $agreement = null;

    public function authorize(): bool
    {
        $this->route('agreement') === null ? $this->building() : $this->agreement();

        return true;
    }

    public function building(): Building
    {
        return $this->managedBuilding ??= Building::allowing('manageBilling', (string) $this->route('building'));
    }

    public function vendor(): Organization
    {
        return app(TenantContext::class)->organization() ?? throw new AuthorizationException;
    }

    public function agreement(): InstallationAgreement
    {
        return $this->agreement ??= InstallationAgreement::query()->collectedBy($this->building(), $this->vendor()->id)->findOrFail((int) $this->route('agreement'));
    }

    /** @return Terms */
    public function terms(): array
    {
        /** @var Terms */
        return $this->validated();
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        // No part is less than 0.01.
        $least = max(1, $this->integer('installment_count')) / 100;

        return [
            'flat_id' => ['required', 'integer', Rule::exists('flats', 'id')->where('building_id', $this->building()->id)->where('is_deleted', false)],
            'agreement_no' => ['required', 'string', 'max:100'],
            'description' => ['required', 'string', 'max:200'],
            'principal_amount' => ['required', 'numeric', 'decimal:0,2', "min:{$least}", 'max:999999999.99'],
            'installment_count' => ['required', 'integer', 'min:1', 'max:120'],
            'start_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before:2100-01-01'],
        ];
    }
}
