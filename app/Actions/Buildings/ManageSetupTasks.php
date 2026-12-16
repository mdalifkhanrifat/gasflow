<?php

namespace App\Actions\Buildings;

use App\Models\Buildings\Building;
use App\Models\Buildings\SetupTask;
use App\Models\Organizations\Organization;
use App\Models\User;
use App\Services\Lifecycle\StatusRegistry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Adds, changes and moves the setup tasks of a building (setup.manage,
 * module.system_setup). The database holds the same rules (permission,
 * feature, owner or building_manager grant, transitions, an assignee who can
 * access the building, completion stamped once; V7.50); the checks here
 * answer with field errors in the user's language.
 */
final class ManageSetupTasks
{
    private const string ENTITY = 'building_setup_tasks';

    public function __construct(private readonly StatusRegistry $statuses) {}

    /**
     * The people a writer of the organization may assign: its active members
     * (the organization works in the building, so they can access it), by
     * name, found by name or email.
     *
     * @return Builder<User>
     */
    public function assignees(Organization $organization, ?string $search = null): Builder
    {
        return User::query()
            ->select('users.*')
            ->join('organization_memberships', 'organization_memberships.user_id', '=', 'users.id')
            ->where('organization_memberships.organization_id', $organization->id)
            ->where('organization_memberships.status', 'active')
            ->where('organization_memberships.is_deleted', false)
            ->when($search !== null && $search !== '', function (Builder $query) use ($search): void {
                $pattern = '%'.addcslashes((string) $search, '%_\\').'%';
                $query->where(fn (Builder $match) => $match->where('users.name', 'ilike', $pattern)->orWhere('users.email', 'ilike', $pattern));
            })
            ->orderBy('users.name')
            ->orderBy('users.id');
    }

    /**
     * @param  array<string, mixed>  $details  validated by SaveSetupTaskRequest
     */
    public function create(Building $building, Organization $organization, array $details): SetupTask
    {
        $task = new SetupTask;
        $task->forceFill([...$this->columns($organization, $details), 'building_id' => $building->id])->save();

        return $this->reload($task);
    }

    /**
     * @param  array<string, mixed>  $details  validated by SaveSetupTaskRequest
     *
     * @throws ValidationException when the task is completed or cancelled
     */
    public function update(SetupTask $task, Organization $organization, array $details): SetupTask
    {
        if (! $task->isOpen()) {
            throw ValidationException::withMessages(['task' => __('buildings.setup_task_closed')]);
        }
        $task->forceFill($this->columns($organization, $details))->save();

        return $this->reload($task);
    }

    /**
     * @throws ValidationException when the task may not move there
     */
    public function moveTo(SetupTask $task, string $status): SetupTask
    {
        if (! $this->statuses->canTransition(self::ENTITY, $task->status, $status)) {
            throw ValidationException::withMessages(['status' => __('buildings.setup_task_move_refused')]);
        }

        return $this->reload($task->transitionTo($status));
    }

    public function reload(SetupTask $task): SetupTask
    {
        return $task->refresh()->load(['area', 'zone', 'assignee', 'completer']);
    }

    /**
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     *
     * @throws ValidationException when the assignee is not one of the organization's people
     */
    private function columns(Organization $organization, array $details): array
    {
        $assignee = $details['assignee'] ?? null;
        $assigneeId = null;
        if (is_string($assignee)) {
            $assigneeId = $this->assignees($organization)->where('users.public_id', $assignee)->value('users.id')
                ?? throw ValidationException::withMessages(['assignee' => __('buildings.setup_assignee_unknown')]);
        }

        return [
            'setup_area_code' => $details['area'],
            'pipeline_zone_id' => $details['pipeline_zone'] ?? null,
            'title' => $details['title'],
            'assigned_user_id' => $assigneeId,
            'due_date' => $details['due_date'] ?? null,
            'notes' => $details['notes'] ?? null,
        ];
    }
}
