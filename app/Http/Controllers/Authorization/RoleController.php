<?php

namespace App\Http\Controllers\Authorization;

use App\Http\Controllers\Controller;
use App\Http\Resources\Authorization\RoleResource;
use App\Models\Authorization\Role;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class RoleController extends Controller
{
    /**
     * The roles of one scope (role.view), for the role pickers; the building
     * roles also for a holder of building_membership.assign, who places
     * people with them (D71-3).
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $scope = $request->validate(['scope' => ['required', Rule::in(['platform', 'organization', 'building'])]])['scope'];
        if ($scope !== 'building' || Gate::denies('building_membership.assign')) {
            Gate::authorize('role.view');
        }

        return RoleResource::collection(Role::query()
            ->active()
            ->where('scope', $scope)
            ->orderBy('code')
            ->get());
    }
}
