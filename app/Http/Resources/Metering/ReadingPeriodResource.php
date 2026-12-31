<?php

namespace App\Http\Resources\Metering;

use App\Models\Metering\ReadingPeriod;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A reading period as the API shows it, inside its building.
 *
 * @mixin ReadingPeriod
 */
class ReadingPeriodResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        [$first, $last] = $this->readingDays();

        return [
            'id' => $this->id,
            'year' => $this->period_year,
            'month' => $this->period_month,
            'starts_on' => $this->starts_on->toDateString(),
            'ends_on' => $this->ends_on->toDateString(),
            'status' => $this->status,
            'reading_days' => ['first' => $first, 'last' => $last],
            'locked_at' => $this->locked_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
