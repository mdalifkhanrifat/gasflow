<?php

namespace App\Http\Middleware;

use App\Models\Buildings\Building;
use App\Services\Tenancy\TenantChoice;
use App\Services\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Finds the building the request works in, inside its organization: the one
 * the user chose, while it is available, the organization may still access
 * it (its own, or an active grant in force today) and the user still holds a
 * permission there (BuildingPolicy). Without a choice the
 * request covers all of the organization's buildings. Runs after
 * SetPostgresTenantContext, so the building is read within the organization.
 */
final class ResolveBuildingContext
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function handle(Request $request, Closure $next): Response
    {
        $organization = $this->tenant->organization();
        $choice = $request->hasSession() ? TenantChoice::from($request->session()) : null;

        if ($organization !== null && $choice?->buildingId !== null) {
            $building = Building::query()->active()->accessibleBy($organization->id)->whereKey($choice->buildingId)->first();
            $building = $building !== null && $request->user()?->can('view', $building) ? $building : null;

            $this->tenant->enterBuilding($building);

            if ($building === null) {
                $choice->inBuilding(null)->keepIn($request->session());
            }
        }

        return $next($request);
    }
}
