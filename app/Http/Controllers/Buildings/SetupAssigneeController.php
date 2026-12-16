<?php

namespace App\Http\Controllers\Buildings;

use App\Actions\Buildings\ManageSetupTasks;
use App\Http\Controllers\Controller;
use App\Models\Buildings\Building;
use App\Models\User;
use App\Services\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The people a writer of a building's setup tasks may assign (the picker):
 * the context organization's active members, found by name or email
 * (search), at most 20, as public id and name.
 */
class SetupAssigneeController extends Controller
{
    private const int LIMIT = 20;

    public function index(Request $request, string $building, TenantContext $tenant, ManageSetupTasks $tasks): JsonResponse
    {
        Building::allowing('manageSetup', $building);
        $organization = $tenant->organization() ?? throw new AuthorizationException;
        $search = mb_substr(trim($request->string('search')->toString()), 0, 100);

        return new JsonResponse(['data' => $tasks->assignees($organization, $search)->limit(self::LIMIT)->get()
            ->map(fn (User $user): array => ['id' => $user->public_id, 'name' => $user->name])->all()]);
    }
}
