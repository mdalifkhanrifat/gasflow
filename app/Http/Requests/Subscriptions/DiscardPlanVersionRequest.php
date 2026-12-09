<?php

namespace App\Http\Requests\Subscriptions;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Discards a draft version (platform.catalogue.manage).
 */
class DiscardPlanVersionRequest extends FormRequest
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
        return [];
    }
}
