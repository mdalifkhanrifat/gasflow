<?php

namespace App\Http\Controllers\Identity;

use App\Http\Controllers\Controller;
use App\Http\Resources\Identity\CurrentUserResource;
use App\Models\Organizations\Organization;
use App\Models\User;
use App\Services\Authorization\Permissions;
use App\Services\Identity\TwoFactorRequirement;
use App\Services\Tenancy\TenantContext;
use Illuminate\Http\Request;

class CurrentUserController extends Controller
{
    /**
     * The signed-in user (with whether two-factor is on and required), the
     * organizations they may work in, and what they may do here.
     */
    public function show(Request $request, Permissions $permissions, TenantContext $tenant, TwoFactorRequirement $twoFactor): CurrentUserResource
    {
        /** @var User $user */
        $user = $request->user();

        return new CurrentUserResource(
            $user,
            Organization::query()->workableBy($user->id)->orderBy('name')->orderBy('id')->get(),
            $user->platformRoleCodes(),
            $permissions->codes(),
            $tenant,
            $twoFactor->appliesTo($user),
        );
    }
}
