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
     * The roles of one scope (role.view), for the role pickers.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('role.view');
        $scope = $request->validate(['scope' => ['required', Rule::in(['platform', 'organization', 'building'])]])['scope'];

        return RoleResource::collection(Role::query()
            ->active()
            ->where('scope', $scope)
            ->orderBy('code')
            ->get());
    }
}
