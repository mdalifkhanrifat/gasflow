<?php

namespace App\Http\Requests\Subscriptions;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Switches a plan's default features on and off (platform.catalogue.manage):
 * `features: [{"feature": "module.billing", "enabled": true}, ...]`.
 */
class UpdatePlanTemplatesRequest extends FormRequest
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
        return [
            'features' => ['required', 'array', 'min:1'],
            'features.*.feature' => ['required', 'string', 'distinct', Rule::exists('feature_catalog', 'feature_code')->where('is_deleted', false)],
            'features.*.enabled' => ['required', 'boolean'],
        ];
    }

    /**
     * @return array<string, bool> enabled by feature code
     */
    public function features(): array
    {
        /** @var list<array{feature: string, enabled: bool}> $features */
        $features = $this->validated('features');

        return array_column(array_map(fn (array $row): array => [$row['feature'], (bool) $row['enabled']], $features), 1, 0);
    }
}
