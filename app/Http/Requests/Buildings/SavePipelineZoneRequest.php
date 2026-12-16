<?php

namespace App\Http\Requests\Buildings;

use App\Models\Buildings\Building;
use App\Models\Buildings\PipelineZone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A pipeline zone's details, new or changed (setup.manage in its building,
 * module.system_setup in its plan). A building the user may not write in is
 * not found before anything is validated, and so is a zone outside it, so
 * the unique code tells nothing about them. The code is unique in the building, deleted zones included: a
 * restored one needs it back.
 */
class SavePipelineZoneRequest extends FormRequest
{
    private ?Building $managedBuilding = null;

    private ?PipelineZone $changedZone = null;

    public function authorize(): bool
    {
        $this->building();
        if ($this->route('zone') !== null) {
            $this->zone();
        }

        return true;
    }

    /**
     * The zone being changed, a live one of the building, or a 404.
     */
    public function zone(): PipelineZone
    {
        return $this->changedZone ??= $this->building()->pipelineZones()->live()->findOrFail((int) $this->route('zone'));
    }

    /**
     * The building of the zone, or a 404.
     */
    public function building(): Building
    {
        return $this->managedBuilding ??= Building::allowing('manageSetup', (string) $this->route('building'));
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'code' => [
                'required', 'string', 'max:40', 'regex:/^[A-Z0-9][A-Z0-9-]*$/',
                Rule::unique('pipeline_zones', 'code')->where('building_id', $this->building()->id)->ignore($this->route('zone')),
            ],
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
