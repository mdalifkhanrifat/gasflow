<?php

namespace App\Http\Requests\Metering;

use App\Http\Requests\Concerns\WorksOnMeter;
use App\Models\Metering\MeterHandover;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Cancels a handover of this meter entered by mistake, with a reason.
 */
class CancelMeterHandoverRequest extends FormRequest
{
    use WorksOnMeter;

    /**
     * The handover, or a 404.
     */
    public function handover(): MeterHandover
    {
        return $this->meter()->handovers()->live()->findOrFail((int) $this->route('handover'));
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'max:500']];
    }
}
