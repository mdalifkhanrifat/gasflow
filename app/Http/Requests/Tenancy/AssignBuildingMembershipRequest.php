<?php

namespace App\Http\Requests\Tenancy;

use App\Services\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Places a member of the request's organization in a building with building
 * roles. The permission (building_membership.assign) counts in that
 * building, so the action checks it once the building is known.
 */
class AssignBuildingMembershipRequest extends FormRequest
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
            'building' => ['required', 'string', 'max:26'],
            'membership' => ['required', 'integer'],
            'roles' => ['array'],
            'roles.*' => ['string', 'distinct', Rule::exists('roles', 'code')->where('scope', 'building')->where('is_active', true)],
        ];
    }
}
