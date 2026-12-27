<?php

namespace App\Http\Requests\Concerns;

use App\Models\Buildings\Building;
use App\Models\Metering\MeterReading;
use App\Models\Metering\ReadingPeriod;

/**
 * For every request that writes readings of a period. A building where the
 * user may not do so, a period not of it, or a reading not of that period is
 * not found before anything is validated.
 */
trait WorksOnReadings
{
    use TakesReadings;

    private ?Building $managedBuilding = null;

    private ?ReadingPeriod $period = null;

    private ?MeterReading $reading = null;

    /**
     * The BuildingPolicy ability the request needs.
     */
    abstract protected function ability(): string;

    public function authorize(): bool
    {
        $this->route('reading') === null ? $this->period() : $this->reading();

        return true;
    }

    public function building(): Building
    {
        return $this->managedBuilding ??= Building::allowing($this->ability(), (string) $this->route('building'));
    }

    public function period(): ReadingPeriod
    {
        return $this->period ??= $this->building()->readingPeriods()->live()->findOrFail((int) $this->route('period'));
    }

    public function reading(): MeterReading
    {
        return $this->reading ??= $this->period()->readings()->live()->findOrFail((int) $this->route('reading'));
    }

    /**
     * The reading and when it was taken; SubmitReadings checks how they fit.
     *
     * @return array<string, list<string>>
     */
    protected function takenRules(): array
    {
        return ['reading' => ['required', ...$this->readingRules()], 'taken_at' => ['nullable', 'date']];
    }
}
