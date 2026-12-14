<?php

namespace App\Http\Requests\Buildings;

use App\Models\Buildings\Building;
use App\Services\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A building's details, new (building.create) or changed (building.update,
 * checked on the building by the controller). The code is unique in the
 * organization, deleted buildings included: a restored one needs it back.
 */
class SaveBuildingRequest extends FormRequest
{
    public const array BILLING_MODES = ['internal_cost_allocation', 'authorized_meter_billing'];

    public function authorize(): bool
    {
        return $this->isMethod('PUT') || ($this->user()?->can('create', Building::class) ?? false);
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(TenantContext $tenant): array
    {
        return [
            'code' => [
                'required', 'string', 'max:60', 'regex:/^[A-Z0-9][A-Z0-9-]*$/',
                Rule::unique('buildings', 'code')
                    ->where('tenant_organization_id', $tenant->organization()?->id)
                    ->ignore($this->route('building'), 'public_id'),
            ],
            'name' => ['required', 'string', 'max:180'],
            'address' => ['nullable', 'string', 'max:1000'],
            'city' => ['nullable', 'string', 'max:100'],
            'district' => ['nullable', 'string', 'max:100'],
            'billing_mode' => ['required', 'string', Rule::in(self::BILLING_MODES)],
            'utility_account_reference' => ['nullable', 'string', 'max:120'],
        ];
    }
}
