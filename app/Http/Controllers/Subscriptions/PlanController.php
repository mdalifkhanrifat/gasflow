<?php

namespace App\Http\Controllers\Subscriptions;

use App\Http\Controllers\Controller;
use App\Http\Resources\Subscriptions\PlanResource;
use App\Models\Subscriptions\SaasPlan;
use App\Models\User;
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
        return PlanResource::collection(SaasPlan::catalogueFor($this->reader($request))->get());
    }

    /**
     * One plan of the catalogue by its code; a plan the user may not read
     * is not found.
     */
    public function show(Request $request, string $plan): PlanResource
    {
        return new PlanResource(SaasPlan::catalogueFor($this->reader($request))->where('code', $plan)->firstOrFail());
    }

    private function reader(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
