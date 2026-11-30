<?php

namespace App\Http\Requests\Tenancy;

use App\Services\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The building roles of a placement; the permission is checked in its
 * building by the policy.
 */
class ChangeBuildingRolesRequest extends FormRequest
{
    public function authorize(TenantContext $tenant): bool
    {
        return $this->user() !== null && $tenant->organization() !== null;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'roles' => ['present', 'array'],
            'roles.*' => ['string', 'distinct', Rule::exists('roles', 'code')->where('scope', 'building')->where('is_active', true)],
        ];
    }
}
