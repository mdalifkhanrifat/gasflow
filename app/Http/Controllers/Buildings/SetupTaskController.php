<?php

namespace App\Http\Controllers\Buildings;

use App\Actions\Buildings\ManageSetupTasks;
use App\Http\Controllers\Controller;
use App\Http\Requests\Buildings\SaveSetupTaskRequest;
use App\Http\Resources\Buildings\SetupTaskResource;
use App\Models\Buildings\Building;
use App\Models\Buildings\SetupArea;
use App\Services\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * The setup tasks of one building, by due day (none last), optionally of
 * one area or status (filter[area], filter[status]); beside them whether the
 * user writes them (meta.manages) and the areas a task may name (meta.areas,
 * each name in every language). A building, or a task in it, that the user
 * may not read (or, for a write, not manage) is not found.
 */
class SetupTaskController extends Controller
{
    public function index(Request $request, string $building): AnonymousResourceCollection
    {
        $record = Building::allowing('viewSetup', $building);
        $area = $request->input('filter.area');
        $status = $request->input('filter.status');

        $tasks = $record->setupTasks()->live()
            ->when(is_string($area), fn ($query) => $query->where('setup_area_code', $area))
            ->when(is_string($status), fn ($query) => $query->where('status', $status))
            ->with(['area', 'zone', 'assignee', 'completer'])
            ->orderByRaw('due_date asc nulls last')->orderBy('id')
            ->get();

        return SetupTaskResource::collection($tasks)->additional(['meta' => [
            'manages' => Gate::allows('manageSetup', $record),
            'areas' => SetupArea::usable()->get()->map(fn (SetupArea $area): array => ['code' => $area->code, 'name' => $area->translated('name')])->all(),
        ]]);
    }

    public function store(SaveSetupTaskRequest $request, TenantContext $tenant, ManageSetupTasks $tasks): JsonResponse
    {
        $organization = $tenant->organization() ?? throw new AuthorizationException;

        return (new SetupTaskResource($tasks->create($request->building(), $organization, $request->validated())))->response()->setStatusCode(201);
    }

    /**
     * Changes an open task's details.
     */
    public function update(SaveSetupTaskRequest $request, TenantContext $tenant, ManageSetupTasks $tasks): SetupTaskResource
    {
        $organization = $tenant->organization() ?? throw new AuthorizationException;

        return new SetupTaskResource($tasks->update($request->task(), $organization, $request->validated()));
    }
}
