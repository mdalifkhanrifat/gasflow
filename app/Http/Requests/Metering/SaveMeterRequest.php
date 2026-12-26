<?php

namespace App\Http\Requests\Metering;

use App\Http\Requests\Concerns\DescribesMeter;
use App\Models\Buildings\Building;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A meter's details, new or changed (meter.manage in its building). A
 * building the user may not write in is not found before anything is
 * validated. The type is an active one, named once: it never changes.
 */
class SaveMeterRequest extends FormRequest
{
    use DescribesMeter;

    private ?Building $managedBuilding = null;

    public function authorize(): bool
    {
        $this->building();

        return true;
    }

    /**
     * The building of the meter, or a 404.
     */
    public function building(): Building
    {
        return $this->managedBuilding ??= Building::allowing('manageMeters', (string) $this->route('building'));
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $meterId = $this->route('meter') === null ? null : (int) $this->route('meter');

        return [
            ...$this->meterRules($this->building(), $meterId),
            'meter_type' => $meterId !== null ? ['prohibited'] : ['required', 'string',
                Rule::exists('meter_type_catalog', 'code')->where('status', 'active')->where('is_deleted', false)],
        ];
    }
}
