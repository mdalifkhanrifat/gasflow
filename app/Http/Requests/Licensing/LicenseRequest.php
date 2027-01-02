<?php

namespace App\Http\Requests\Licensing;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The license page, and a new license as the text of its file
 * (platform.license.manage).
 */
class LicenseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('platform.license.manage') ?? false;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return $this->isMethodSafe() ? [] : ['document' => ['required', 'string', 'max:20000']];
    }
}
