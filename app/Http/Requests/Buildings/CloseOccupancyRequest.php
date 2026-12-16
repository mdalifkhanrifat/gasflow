<?php

namespace App\Http\Requests\Buildings;

use App\Models\Buildings\Building;
use App\Models\Buildings\FlatOccupancy;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Ends an occupancy on its last day, or cancels one entered by mistake
 * (occupancy.manage). A building the user may not write in, or an occupancy
 * of another flat, is not found.
 */
class CloseOccupancyRequest extends FormRequest
{
    private ?FlatOccupancy $occupancy = null;

    public function authorize(): bool
    {
        $this->occupancy();

        return true;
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
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $occupancy = $this->occupancy();

        return [
            'status' => ['required', 'in:ended,cancelled'],
            'valid_to' => [$occupancy->valid_to === null ? 'required_if:status,ended' : 'nullable', 'nullable', 'date_format:Y-m-d',
                'after_or_equal:'.$occupancy->valid_from->toDateString()],
        ];
    }
}
