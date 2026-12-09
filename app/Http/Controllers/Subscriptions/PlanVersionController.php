<?php

namespace App\Http\Controllers\Subscriptions;

use App\Actions\Subscriptions\ManagePlanVersions;
use App\Http\Controllers\Controller;
use App\Http\Requests\Subscriptions\CreatePlanVersionRequest;
use App\Http\Requests\Subscriptions\DiscardPlanVersionRequest;
use App\Http\Requests\Subscriptions\UpdatePlanVersionRequest;
use App\Http\Resources\Subscriptions\PlanResource;
use App\Models\Subscriptions\SaasPlan;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The versions of a plan (platform.catalogue.manage, D75-5). Every answer is
 * the whole plan, because a version's change also moves the end of the
 * version it follows.
 */
class PlanVersionController extends Controller
{
    /**
     * A new draft version: the version it follows ends the day before.
     */
    public function store(CreatePlanVersionRequest $request, string $plan, ManagePlanVersions $versions): JsonResponse
    {
        /** @var array{billing_interval: string, effective_from: string, copy_from?: string|null, price?: string|null, currency?: string|null, trial_days?: int|null} $terms */
        $terms = $request->validated();
        $versions->open(SaasPlan::readableBy(self::user($request), $plan), $terms);

        return (new PlanResource(SaasPlan::readableBy(self::user($request), $plan)))->response()->setStatusCode(201);
    }

    /**
     * Changes a draft version.
     */
    public function update(UpdatePlanVersionRequest $request, string $plan, int $version, ManagePlanVersions $versions): PlanResource
    {
        $versions->revise(SaasPlan::readableBy(self::user($request), $plan)->versions()->whereKey($version)->firstOrFail(), $request->changes());

        return new PlanResource(SaasPlan::readableBy(self::user($request), $plan));
    }

    /**
     * Discards a draft version; the version it followed is open-ended again.
     */
    public function destroy(DiscardPlanVersionRequest $request, string $plan, int $version, ManagePlanVersions $versions): PlanResource
    {
        $versions->discard(SaasPlan::readableBy(self::user($request), $plan)->versions()->whereKey($version)->firstOrFail());

        return new PlanResource(SaasPlan::readableBy(self::user($request), $plan));
    }

    private static function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
