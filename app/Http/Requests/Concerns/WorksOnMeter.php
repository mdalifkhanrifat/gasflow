<?php

namespace App\Http\Requests\Concerns;

use App\Models\Buildings\Building;
use App\Models\Metering\Meter;

/**
 * For every request that works on one meter (meter.manage in its building). A building the user may
 * not write in, or a meter not live in it, is not found before anything is
 * validated. Days are the building's, and never in the future.
 */
trait WorksOnMeter
{
    use DescribesMeter;

    private ?Building $managedBuilding = null;

    private ?Meter $meter = null;

    public function authorize(): bool
    {
        $this->meter();

        return true;
    }

    /**
     * The building of the meter, or a 404.
     */
    public function building(): Building
    {
        return $this->managedBuilding ??= Building::allowing('manageMeters', (string) $this->route('building'));
    }

    /**
     * The meter, or a 404.
     */
    public function meter(): Meter
    {
        return $this->meter ??= $this->building()->meters()->live()->findOrFail((int) $this->route('meter'));
    }

    /**
     * @return list<string>
     */
    protected function dayRules(): array
    {
        return ['required', 'date_format:Y-m-d', 'before_or_equal:'.now($this->building()->timezone)->toDateString()];
    }

    /**
     * The closing reading is required, except on a faulty meter, which then
     * needs a reason.
     *
     * @return array<string, list<string>>
     */
    protected function closingRules(): array
    {
        $faulty = $this->meter()->status === 'faulty';

        return [
            'closing_reading' => [$faulty ? 'nullable' : 'required', ...$this->readingRules()],
            'reason' => [...($faulty ? ['required_without:closing_reading'] : []), 'nullable', 'string', 'max:500'],
        ];
    }
}
