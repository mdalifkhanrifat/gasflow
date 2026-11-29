<?php

namespace App\Actions\Tenancy;

use App\Models\Buildings\Building;
use App\Models\Organizations\Organization;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * A signed-in user chooses a building of their current organization to work
 * in (or none, for all of them): an available building the organization owns
 * or holds an active grant for, where the user holds a permission (an
 * organization role, or a building role there; BuildingPolicy). The choice
 * takes effect from the next request.
 */
final class ChooseBuilding
{
    /**
     * @throws ValidationException without an organization, or for a building outside it
     */
    public function handle(?Organization $organization, ?string $publicId, Session $session): ?Building
    {
        if ($organization === null) {
            throw ValidationException::withMessages(['building' => __('tenancy.organization_required')]);
        }

        $building = $publicId === null ? null : Building::query()
            ->active()
            ->accessibleBy($organization->id)
            ->where('public_id', $publicId)
            ->first();

        if ($publicId !== null && ($building === null || Gate::denies('view', $building))) {
            throw ValidationException::withMessages(['building' => __('tenancy.building_unavailable')]);
        }

        TenantChoice::from($session)->inOrganization($organization->id)->inBuilding($building?->id)->keepIn($session);

        return $building;
    }
}
