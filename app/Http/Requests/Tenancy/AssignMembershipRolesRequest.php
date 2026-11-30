<?php

namespace App\Http\Requests\Tenancy;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The organization roles a member holds from now on (membership.assign_role).
 */
class AssignMembershipRolesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('membership.assign_role') ?? false;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'roles' => ['present', 'array'],
            'roles.*' => ['string', 'distinct', Rule::exists('roles', 'code')->where('scope', 'organization')->where('is_active', true)],
        ];
    }
}
