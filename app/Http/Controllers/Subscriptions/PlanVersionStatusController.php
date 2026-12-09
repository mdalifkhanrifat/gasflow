<?php

namespace App\Http\Controllers\Subscriptions;

use App\Actions\Subscriptions\ManagePlanVersions;
use App\Http\Controllers\Controller;
use App\Http\Requests\Subscriptions\UpdatePlanVersionStatusRequest;
use App\Http\Resources\Subscriptions\PlanResource;
use App\Models\Subscriptions\SaasPlan;
use App\Models\User;

class PlanVersionStatusController extends Controller
{
    /**
     * Offers a draft version or retires an offered one (platform.catalogue.manage).
     */
    public function update(UpdatePlanVersionStatusRequest $request, string $plan, int $version, ManagePlanVersions $versions): PlanResource
    {
        /** @var User $user */
        $user = $request->user();
        $versions->moveTo(
            SaasPlan::readableBy($user, $plan)->versions()->whereKey($version)->firstOrFail(),
            $request->string('status')->toString(),
        );

        return new PlanResource(SaasPlan::readableBy($user, $plan));
    }
}
