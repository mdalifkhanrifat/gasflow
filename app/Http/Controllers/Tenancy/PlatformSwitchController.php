<?php

namespace App\Http\Controllers\Tenancy;

use App\Actions\Tenancy\LeaveOrganizationSwitch;
use App\Actions\Tenancy\SwitchIntoOrganization;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenancy\ChooseOrganizationRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class PlatformSwitchController extends Controller
{
    /**
     * Platform staff work in this organization from the next request on (audited).
     */
    public function update(ChooseOrganizationRequest $request, SwitchIntoOrganization $switch): Response
    {
        $switch->handle(
            $request->string('organization')->toString(),
            $request->ip(),
            $request->userAgent(),
            $request->session(),
        );

        return response()->noContent();
    }

    /**
     * Platform staff leave the organization they switched into (audited).
     */
    public function destroy(Request $request, LeaveOrganizationSwitch $leave): Response
    {
        $leave->handle($request->ip(), $request->userAgent(), $request->session());

        return response()->noContent();
    }
}
