<?php

namespace App\Http\Controllers\Subscriptions;

use App\Actions\Subscriptions\ManagePlans;
use App\Http\Controllers\Controller;
use App\Http\Requests\Subscriptions\UpdatePlanTemplatesRequest;
use App\Http\Resources\Subscriptions\PlanResource;
use App\Models\Subscriptions\SaasPlan;
use App\Models\User;

class PlanTemplateController extends Controller
{
    /**
     * Switches the plan's default features on and off until it retires
     * (platform.catalogue.manage); a new version copies them.
     */
    public function update(UpdatePlanTemplatesRequest $request, string $plan, ManagePlans $plans): PlanResource
    {
        /** @var User $user */
        $user = $request->user();
        $plans->setDefaultFeatures(SaasPlan::readableBy($user, $plan), $request->features());

        return new PlanResource(SaasPlan::readableBy($user, $plan));
    }
}
