<?php

namespace App\Http\Requests\Metering;

use App\Models\Buildings\Building;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Opens the next reading period of a building (reading_period.manage). Only
 * the first names its first day; without a last day it runs to the end of
 * that month. ManageReadingPeriods checks how the days fit.
 */
class OpenReadingPeriodRequest extends FormRequest
{
    private ?Building $managedBuilding = null;

    public function authorize(): bool
    {
        $this->building();

        return true;
    }

    /**
     * The building, or a 404.
     */
    public function building(): Building
    {
        return $this->managedBuilding ??= Building::allowing('manageReadingPeriods', (string) $this->route('building'));
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'starts_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:'.now($this->building()->timezone)->toDateString()],
            'ends_on' => ['nullable', 'date_format:Y-m-d'],
        ];
    }
}
