<?php

namespace App\Http\Requests\Tenancy;

use App\Models\Tenancy\BuildingAccessGrant;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A grant names an own building and the grantee by their public ids, the
 * access role and the days (building_access.grant).
 */
class GrantBuildingAccessRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', BuildingAccessGrant::class) ?? false;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'building' => ['required', 'string', 'max:26'],
            'grantee' => ['required', 'string', 'max:26'],
            'access_role' => ['required', Rule::in(BuildingAccessGrant::ACCESS_ROLES)],
            'valid_from' => ['required', 'date_format:Y-m-d'],
            'valid_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:valid_from'],
        ];
    }
}
