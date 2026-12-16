<?php

namespace App\Http\Requests\Buildings;

use App\Models\Buildings\Building;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A new gas vendor of a building from a day (ownership.manage, owner
 * organization only), named by its public id from the gas vendor
 * directory. A building the user may not write in is not found before
 * anything is validated.
 */
class AssignVendorRequest extends FormRequest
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
        return $this->managedBuilding ??= Building::allowing('manageOwnership', (string) $this->route('building'));
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'vendor' => ['required', 'string', 'max:26'],
            'agreement_reference' => ['nullable', 'string', 'max:120'],
            'valid_from' => ['required', 'date_format:Y-m-d'],
        ];
    }
}
