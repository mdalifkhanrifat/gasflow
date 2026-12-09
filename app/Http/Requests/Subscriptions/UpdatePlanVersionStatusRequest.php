<?php

namespace App\Http\Requests\Subscriptions;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Offers a draft version or retires an offered one (platform.catalogue.manage);
 * its subscribers keep their price.
 */
class UpdatePlanVersionStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('platform.catalogue.manage') ?? false;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return ['status' => ['required', Rule::in(['active', 'retired'])]];
    }
}
