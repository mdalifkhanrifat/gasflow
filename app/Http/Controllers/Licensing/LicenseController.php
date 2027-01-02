<?php

namespace App\Http\Controllers\Licensing;

use App\Actions\Licensing\InstallLicense;
use App\Http\Controllers\Controller;
use App\Http\Requests\Licensing\LicenseRequest;
use App\Http\Resources\Licensing\LicenseResource;
use App\Services\Licensing\LicenseLimits;
use App\Services\Licensing\LicenseState;
use Illuminate\Auth\Access\AuthorizationException;

class LicenseController extends Controller
{
    public function show(LicenseRequest $request, LicenseState $state, LicenseLimits $limits): LicenseResource
    {
        return new LicenseResource($state->check(), $limits->usage(), $state->site());
    }

    /** Works while the installation is locked (licensing.locked_write_routes). */
    public function update(LicenseRequest $request, InstallLicense $install, LicenseState $state, LicenseLimits $limits): LicenseResource
    {
        $install->handle($request->user() ?? throw new AuthorizationException, $request->string('document')->toString(), $request->ip(), $request->userAgent());

        return new LicenseResource($state->check(), $limits->usage(), $state->site());
    }
}
