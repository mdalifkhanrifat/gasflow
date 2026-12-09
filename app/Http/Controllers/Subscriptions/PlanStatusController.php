<?php

namespace App\Http\Controllers\Subscriptions;

use App\Actions\Subscriptions\ManagePlans;
use App\Http\Controllers\Controller;
use App\Http\Requests\Subscriptions\UpdatePlanStatusRequest;
use App\Http\Resources\Subscriptions\PlanResource;
use App\Models\Subscriptions\SaasPlan;
use App\Models\User;

class PlanStatusController extends Controller
{
    /**
     * Offers a draft plan or retires an offered one (platform.catalogue.manage).
     */
    public function update(UpdatePlanStatusRequest $request, string $plan, ManagePlans $plans): PlanResource
    {
        /** @var User $user */
        $user = $request->user();
        $plans->moveTo(SaasPlan::readableBy($user, $plan), $request->string('status')->toString());

        return new PlanResource(SaasPlan::readableBy($user, $plan));
    }
}
