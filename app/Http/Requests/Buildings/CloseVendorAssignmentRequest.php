<?php

namespace App\Http\Requests\Buildings;

use App\Models\Buildings\Building;
use App\Models\Buildings\BuildingVendorAssignment;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Ends a gas vendor assignment on its last day, or cancels one entered by
 * mistake (ownership.manage, owner organization only). A building the user
 * may not write in, or an assignment of another building, is not found.
 */
class CloseVendorAssignmentRequest extends FormRequest
{
    private ?BuildingVendorAssignment $assignment = null;

    public function authorize(): bool
    {
        $this->assignment();

        return true;
    }

    /**
     * The assignment to close, or a 404.
     */
    public function assignment(): BuildingVendorAssignment
    {
        return $this->assignment ??= Building::allowing('manageOwnership', (string) $this->route('building'))
            ->vendorAssignments()->live()->findOrFail((int) $this->route('assignment'));
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'status' => ['required', 'in:ended,cancelled'],
            'valid_to' => ['required_if:status,ended', 'nullable', 'date_format:Y-m-d',
                'after_or_equal:'.$this->assignment()->valid_from->toDateString()],
        ];
    }
}
