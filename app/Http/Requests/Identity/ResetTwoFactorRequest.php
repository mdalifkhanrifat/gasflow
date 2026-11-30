<?php

namespace App\Http\Requests\Identity;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A two-factor reset names its reason (D64-3): kept in the audit entry.
 */
class ResetTwoFactorRequest extends FormRequest
{
    public const int MIN_REASON_LENGTH = 10;

    public function authorize(): bool
    {
        return $this->user()?->can('platform.two_factor_reset') ?? false;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:'.self::MIN_REASON_LENGTH, 'max:500'],
        ];
    }
}
