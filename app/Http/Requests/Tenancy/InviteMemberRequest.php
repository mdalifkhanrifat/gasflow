<?php

namespace App\Http\Requests\Tenancy;

use App\Models\Tenancy\OrganizationMembership;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * An invitation names a person by email, optionally their name, and the
 * organization roles they get (D64-1). Needs membership.invite in the
 * request's organization, and membership.assign_role to give roles.
 */
class InviteMemberRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && $user->can('create', OrganizationMembership::class)
            && ($this->input('roles', []) === [] || $user->can('membership.assign_role'));
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email', 'max:190'],
            'name' => ['nullable', 'string', 'max:160'],
            'roles' => ['array'],
            'roles.*' => ['string', 'distinct', Rule::exists('roles', 'code')->where('scope', 'organization')->where('is_active', true)],
        ];
    }
}
