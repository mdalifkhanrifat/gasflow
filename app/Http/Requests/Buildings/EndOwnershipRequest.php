<?php

namespace App\Http\Requests\Buildings;

use App\Models\Buildings\Building;
use App\Models\Buildings\BuildingOwnership;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The last day of an open-ended owner (ownership.manage, owner organization
 * only): on or after its first day. A building the user may not write in, or
 * an owner of another building, is not found.
 */
class EndOwnershipRequest extends FormRequest
{
    private ?BuildingOwnership $ownership = null;

    public function authorize(): bool
    {
        $this->ownership();

        return true;
    }

    /**
     * The owner to end, or a 404.
     */
    public function ownership(): BuildingOwnership
    {
        return $this->ownership ??= Building::allowing('manageOwnership', (string) $this->route('building'))
            ->ownerships()->findOrFail((int) $this->route('ownership'));
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'valid_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$this->ownership()->valid_from->toDateString()],
        ];
    }
}
