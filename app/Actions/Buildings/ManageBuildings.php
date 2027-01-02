<?php

namespace App\Actions\Buildings;

use App\Models\Buildings\Building;
use App\Models\Organizations\Organization;
use App\Services\Licensing\LicenseLimits;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Adds, changes and deletes the buildings an organization owns
 * (building.create, building.update; D81). The database holds the same rules
 * (permission, owner, unique code, nothing live left behind); the checks here
 * answer with field errors in the user's language.
 */
final class ManageBuildings
{
    public function __construct(private readonly LicenseLimits $limits) {}

    /**
     * @param  array<string, mixed>  $details  validated by SaveBuildingRequest
     */
    public function create(Organization $owner, array $details): Building
    {
        $this->limits->ensureRoomFor('buildings');
        $building = new Building;
        $building->forceFill([...$details, 'tenant_organization_id' => $owner->id])->save();

        return $building;
    }

    /**
     * @param  array<string, mixed>  $details  validated by SaveBuildingRequest
     */
    public function update(Building $building, array $details): Building
    {
        $building->forceFill($details)->save();

        return $building;
    }

    public function moveTo(Building $building, string $status): Building
    {
        return $building->transitionTo($status);
    }

    /**
     * @throws ValidationException while the building has flats or grants
     */
    public function delete(Building $building): void
    {
        if (DB::table('flats')->where('building_id', $building->id)->where('is_deleted', false)->exists()) {
            throw ValidationException::withMessages(['building' => __('buildings.has_flats')]);
        }
        if (DB::table('building_access_grants')->where('building_id', $building->id)->where('is_deleted', false)
            ->whereIn('status', ['pending', 'active'])->exists()) {
            throw ValidationException::withMessages(['building' => __('buildings.has_grants')]);
        }

        $building->delete();
    }
}
