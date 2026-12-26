<?php

namespace App\Http\Requests\Buildings;

use App\Http\Requests\Concerns\TakesReadings;
use App\Models\Buildings\Building;
use App\Models\Buildings\FlatOccupancy;
use App\Models\Metering\Meter;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * Ends an occupancy on its last day, or cancels one entered by mistake
 * (occupancy.manage). While a meter is billed to it, its last reading is
 * needed too, and meter.manage. A building the user may not write in, or an occupancy
 * of another flat, is not found.
 */
class CloseOccupancyRequest extends FormRequest
{
    use TakesReadings;

    private ?FlatOccupancy $occupancy = null;

    public function authorize(): bool
    {
        return $this->billedMeter() === null || Gate::allows('manageMeters', $this->occupancy()->flat?->building);
    }

    /**
     * The occupancy to close, or a 404.
     */
    public function occupancy(): FlatOccupancy
    {
        return $this->occupancy ??= Building::allowing('manageOccupancy', (string) $this->route('building'))
            ->flats()->live()->findOrFail((int) $this->route('flat'))
            ->occupancies()->live()->findOrFail((int) $this->route('occupancy'));
    }

    /**
     * The meter to close with the occupancy: none when it is cancelled.
     */
    private function billedMeter(): ?Meter
    {
        return $this->occupancy()->status === 'active' && $this->input('status') === 'ended'
            ? $this->occupancy()->openHandover?->placement?->meter : null;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $occupancy = $this->occupancy();
        $meter = $this->billedMeter();

        return [
            'status' => ['required', 'in:ended,cancelled'],
            'valid_to' => [$occupancy->valid_to === null ? 'required_if:status,ended' : 'nullable', 'nullable', 'date_format:Y-m-d',
                'after_or_equal:'.$occupancy->valid_from->toDateString()],
            ...($meter === null ? ['closing_reading' => ['prohibited']] : $this->closingRulesOf($meter)),
        ];
    }
}
