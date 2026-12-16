<?php

namespace App\Http\Requests\Buildings;

use App\Models\Buildings\Building;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A new owner of a building (ownership.manage, owner organization only), or
 * a correction of an owner's name and phone. The dates and share of an owner
 * do not change: ending it and adding the next owner keeps the history. A
 * building the user may not write in is not found before anything is
 * validated.
 */
class SaveOwnershipRequest extends FormRequest
{
    private ?Building $managedBuilding = null;

    public function authorize(): bool
    {
        $this->building();

        return true;
    }

    /**
     * The building of the owner, or a 404.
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
        $details = [
            'owner_name' => ['required', 'string', 'max:180'],
            'contact_phone' => ['nullable', 'string', 'max:30'],
        ];

        return $this->isMethod('post') ? [
            ...$details,
            'ownership_share' => ['nullable', 'numeric', 'decimal:0,4', 'min:0', 'max:100'],
            'valid_from' => ['required', 'date_format:Y-m-d'],
            'valid_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:valid_from'],
        ] : $details;
    }
}
