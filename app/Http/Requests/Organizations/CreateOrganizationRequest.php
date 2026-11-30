<?php

namespace App\Http\Requests\Organizations;

use App\Models\Organizations\Organization;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A new organization and the email of its first admin (D64-2), by the
 * platform super admin (organization.create).
 */
class CreateOrganizationRequest extends FormRequest
{
    public const array TYPES = ['gas_vendor', 'building_owner', 'management', 'operator', 'other'];

    public function authorize(): bool
    {
        return $this->user()?->can('create', Organization::class) ?? false;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:180'],
            'code' => ['required', 'string', 'max:60', 'regex:/^[A-Z0-9][A-Z0-9-]*$/', Rule::unique('organizations', 'code')],
            'organization_type' => ['required', 'string', Rule::in(self::TYPES)],
            'email' => ['nullable', 'string', 'email', 'max:190'],
            'phone' => ['nullable', 'string', 'max:30'],
            'admin_email' => ['required', 'string', 'email', 'max:190'],
            'admin_name' => ['nullable', 'string', 'max:160'],
        ];
    }
}
