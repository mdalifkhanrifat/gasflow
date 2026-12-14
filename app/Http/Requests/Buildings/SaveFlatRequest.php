<?php

namespace App\Http\Requests\Buildings;

use App\Models\Buildings\Building;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A flat's details, new or changed (flat.manage in its building). A building
 * the user may not write in is not found before anything is validated, so the
 * unique code tells nothing about it. The code is unique in the building,
 * deleted flats included: a restored one needs it back.
 */
class SaveFlatRequest extends FormRequest
{
    private ?Building $managedBuilding = null;

    public function authorize(): bool
    {
        $this->building();

        return true;
    }

    /**
     * The building of the flat, or a 404.
     */
    public function building(): Building
    {
        return $this->managedBuilding ??= Building::allowing('manageFlats', (string) $this->route('building'));
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'code' => [
                'required', 'string', 'max:60', 'regex:/^[A-Z0-9][A-Z0-9-]*$/',
                Rule::unique('flats', 'code')->where('building_id', $this->building()->id)->ignore($this->route('flat')),
            ],
            'floor_label' => ['nullable', 'string', 'max:40'],
            'area_sqft' => ['nullable', 'numeric', 'decimal:0,2', 'min:1', 'max:99999999'],
        ];
    }
}
