<?php

namespace App\Http\Requests\Buildings;

use App\Models\Buildings\Building;
use App\Models\Buildings\SetupTask;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Moves a setup task (setup.manage): to in progress, blocked, completed or
 * cancelled, as its transitions allow. A building the user may not write
 * in, or a task outside it, is not found.
 */
class UpdateSetupTaskStatusRequest extends FormRequest
{
    private ?SetupTask $movedTask = null;

    public function authorize(): bool
    {
        $this->task();

        return true;
    }

    /**
     * The task to move, or a 404.
     */
    public function task(): SetupTask
    {
        return $this->movedTask ??= Building::allowing('manageSetup', (string) $this->route('building'))
            ->setupTasks()->live()->findOrFail((int) $this->route('task'));
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return ['status' => ['required', Rule::in(['in_progress', 'blocked', 'completed', 'cancelled'])]];
    }
}
