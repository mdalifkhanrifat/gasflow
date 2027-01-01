<?php

namespace App\Http\Requests\Billing;

use App\Actions\Billing\ManageBillingSettings;
use App\Models\Billing\BillingSetting;
use App\Models\Buildings\Building;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * How often a building is billed from a day on (tariff.approve). A building
 * the user may not decide for is not found before anything is validated.
 *
 * @phpstan-import-type Schedule from ManageBillingSettings
 */
class StoreBillingSettingRequest extends FormRequest
{
    private ?Building $decidedBuilding = null;

    public function authorize(): bool
    {
        $this->building();

        return true;
    }

    public function building(): Building
    {
        return $this->decidedBuilding ??= Building::allowing('decideTariffs', (string) $this->route('building'));
    }

    /** @return Schedule */
    public function details(): array
    {
        /** @var Schedule */
        return $this->validated();
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'effective_from' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before:2100-01-01'],
            'frequency' => ['required', Rule::in(BillingSetting::FREQUENCIES)],
            'cycle_start_day' => ['required', 'integer', 'between:1,28'],
            'second_start_day' => ['required_if:frequency,semi_monthly', 'prohibited_unless:frequency,semi_monthly', 'nullable', 'integer', 'max:28', 'gt:cycle_start_day'],
            'due_after_days' => ['required', 'integer', 'between:0,90'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        $message = (string) __('tariffs.second_day');

        return [
            'second_start_day.required_if' => $message,
            'second_start_day.prohibited_unless' => $message,
            'second_start_day.gt' => $message,
        ];
    }
}
