<?php

namespace App\Http\Requests\Tenancy;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Revokes a grant of an own building (building_access.revoke); final.
 */
class RevokeAccessGrantRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('building_access.revoke') ?? false;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return ['status' => ['required', Rule::in(['revoked'])]];
    }
}
