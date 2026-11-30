<?php

namespace App\Http\Requests\Tenancy;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Suspends, restores or revokes a membership (membership.update); the
 * database allows only the membership transitions (V7.32).
 */
class ChangeMembershipRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('membership.update') ?? false;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return ['status' => ['required', Rule::in(['active', 'suspended', 'revoked'])]];
    }
}
