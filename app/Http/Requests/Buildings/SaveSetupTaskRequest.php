<?php

namespace App\Http\Requests\Buildings;

use App\Models\Buildings\Building;
use App\Models\Buildings\SetupTask;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A setup task's details, new or changed (setup.manage in its building,
 * module.system_setup in its plan). A building the user may not write in,
 * or a task outside it, is not found before anything is validated. The
 * area comes from the catalogue, the zone is a live one of the building and
 * the assignee a user public id (one of the writer's organization's people).
 */
class SaveSetupTaskRequest extends FormRequest
{
    private ?Building $managedBuilding = null;

    private ?SetupTask $changedTask = null;

    public function authorize(): bool
    {
        $this->building();
        if ($this->route('task') !== null) {
            $this->task();
        }

        return true;
    }

    /**
     * The building of the task, or a 404.
     */
    public function building(): Building
    {
        return $this->managedBuilding ??= Building::allowing('manageSetup', (string) $this->route('building'));
    }

    /**
     * The task being changed, a live one of the building, or a 404.
     */
    public function task(): SetupTask
    {
        return $this->changedTask ??= $this->building()->setupTasks()->live()->findOrFail((int) $this->route('task'));
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'area' => ['required', 'string', Rule::exists('setup_area_catalog', 'code')->where('is_active', true)->where('is_deleted', false)],
            'pipeline_zone' => ['nullable', 'integer',
                Rule::exists('pipeline_zones', 'id')->where('building_id', $this->building()->id)->where('is_deleted', false)],
            'title' => ['required', 'string', 'max:180'],
            'assignee' => ['nullable', 'string', 'max:40'],
            'due_date' => ['nullable', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
