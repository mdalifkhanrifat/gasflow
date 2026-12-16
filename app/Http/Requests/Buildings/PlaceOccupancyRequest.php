<?php

namespace App\Http\Requests\Buildings;

use App\Models\Buildings\Building;
use App\Models\Buildings\Flat;
use App\Models\Buildings\FlatOccupancy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Places a customer of the organization in a flat (occupancy.manage). A
 * building the user may not write in, or a flat not live in it, is not found.
 */
class PlaceOccupancyRequest extends FormRequest
{
    private ?Flat $flat = null;

    public function authorize(): bool
    {
        $this->flat();

        return true;
    }

    /**
     * The flat, or a 404.
     */
    public function flat(): Flat
    {
        return $this->flat ??= Building::allowing('manageOccupancy', (string) $this->route('building'))
            ->flats()->live()->findOrFail((int) $this->route('flat'));
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'customer' => ['required', 'string', 'max:26'],
            'occupancy_type' => ['required', Rule::in(FlatOccupancy::TYPES)],
            'valid_from' => ['required', 'date_format:Y-m-d'],
            'valid_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:valid_from'],
            'is_primary_contact' => ['sometimes', 'boolean'],
        ];
    }
}
