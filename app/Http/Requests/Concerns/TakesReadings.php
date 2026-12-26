<?php

namespace App\Http\Requests\Concerns;

use App\Models\Metering\Meter;

/**
 * For every request that takes a reading of a meter.
 */
trait TakesReadings
{
    /**
     * @return list<string>
     */
    protected function readingRules(): array
    {
        return ['numeric', 'decimal:0,6', 'min:0', 'max:9999999999999'];
    }

    /**
     * The closing reading is required, except on a faulty meter, which then
     * needs a reason.
     *
     * @return array<string, list<string>>
     */
    protected function closingRulesOf(Meter $meter): array
    {
        $faulty = $meter->status === 'faulty';

        return [
            'closing_reading' => [$faulty ? 'nullable' : 'required', ...$this->readingRules()],
            'reason' => [...($faulty ? ['required_without:closing_reading'] : []), 'nullable', 'string', 'max:500'],
        ];
    }
}
