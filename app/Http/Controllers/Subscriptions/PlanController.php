<?php

namespace App\Http\Controllers\Subscriptions;

use App\Actions\Subscriptions\ManagePlans;
use App\Http\Controllers\Controller;
use App\Http\Requests\Subscriptions\CreatePlanRequest;
use App\Http\Requests\Subscriptions\UpdatePlanRequest;
use App\Http\Resources\Subscriptions\PlanResource;
use App\Models\Subscriptions\SaasPlan;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class PlanController extends Controller
{
    /**
     * The plan catalogue: offered and retired plans for any signed-in user;
     * drafts and templates for a catalogue manager; subscriber counts for
     * the platform (D75-4, D75-7).
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        return PlanResource::collection(SaasPlan::catalogueFor(self::user($request))->get());
    }

    /**
     * A new plan, as a draft with its default features (platform.catalogue.manage).
     */
    public function store(CreatePlanRequest $request, ManagePlans $plans): JsonResponse
    {
        /** @var array{code: string, name: array<string, string|null>, description?: array<string, string|null>, features?: list<string>} $plan */
        $plan = $request->validated();
        $created = $plans->create($plan);

        return (new PlanResource(SaasPlan::readableBy(self::user($request), $created->code)))->response()->setStatusCode(201);
    }

    /**
     * One plan of the catalogue by its code; a plan the user may not read
     * is not found.
     */
    public function show(Request $request, string $plan): PlanResource
    {
        return new PlanResource(SaasPlan::readableBy(self::user($request), $plan));
    }

    /**
     * The plan's name and description (platform.catalogue.manage).
     */
    public function update(UpdatePlanRequest $request, string $plan, ManagePlans $plans): PlanResource
    {
        /** @var array{name: array<string, string|null>, description?: array<string, string|null>} $texts */
        $texts = $request->validated();
        $plans->describe(SaasPlan::readableBy(self::user($request), $plan), $texts);

        return new PlanResource(SaasPlan::readableBy(self::user($request), $plan));
    }

    private static function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
