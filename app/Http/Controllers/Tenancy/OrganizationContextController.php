<?php

namespace App\Http\Controllers\Tenancy;

use App\Actions\Tenancy\ChooseOrganization;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenancy\ChooseOrganizationRequest;
use App\Models\User;
use Illuminate\Http\Response;

class OrganizationContextController extends Controller
{
    /**
     * Work in another organization of the signed-in user from the next request on.
     */
    public function update(ChooseOrganizationRequest $request, ChooseOrganization $choose): Response
    {
        /** @var User $user */
        $user = $request->user();

        $choose->handle(
            $user->id,
            $request->string('organization')->toString(),
            $request->ip(),
            $request->userAgent(),
            $request->session(),
        );

        return response()->noContent();
    }
}
