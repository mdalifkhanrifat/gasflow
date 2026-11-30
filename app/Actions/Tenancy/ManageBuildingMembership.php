<?php

namespace App\Actions\Tenancy;

use App\Models\Buildings\Building;
use App\Models\Organizations\Organization;
use App\Models\Tenancy\BuildingMembership;
use App\Models\Tenancy\OrganizationMembership;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Places a member of the request's organization in a building it may access
 * with building roles, changes those roles, and ends the placement
 * (building_membership.assign in that building). One row per building and
 * member: placing an ended member again reuses it. Another organization's
 * people are out of reach (D68-1); a placement of a member who is no longer
 * active can still be ended (D69).
 */
final class ManageBuildingMembership
{
    /**
     * @param  list<string>  $roleCodes
     *
     * @throws AuthorizationException without building_membership.assign there
     * @throws ValidationException
     */
    public function assign(Organization $organization, string $buildingPublicId, int $membershipId, array $roleCodes): BuildingMembership
    {
        $building = Building::query()
            ->accessibleBy($organization->id)
            ->where('public_id', $buildingPublicId)
            ->first() ?? throw ValidationException::withMessages(['building' => __('tenancy.building_unavailable')]);

        if (Gate::denies('building_membership.assign', $building)) {
            throw new AuthorizationException;
        }

        $member = OrganizationMembership::query()
            ->whereKey($membershipId)
            ->where('organization_id', $organization->id)
            ->where('status', 'active')
            ->first() ?? throw ValidationException::withMessages(['membership' => __('tenancy.member_not_active')]);

        $placement = BuildingMembership::query()
            ->where('building_id', $building->id)
            ->where('organization_membership_id', $member->id)
            ->first();

        if ($placement === null) {
            $placement = new BuildingMembership;
            $placement->forceFill(['building_id' => $building->id, 'organization_membership_id' => $member->id])->save();
        } elseif ($placement->status !== 'active') {
            $this->write($placement, ['status' => 'active', 'valid_from' => DB::raw('clock_timestamp()'), 'valid_to' => null]);
        }

        $this->syncRoles($placement, $roleCodes);

        return $placement->refresh();
    }

    /**
     * @param  list<string>  $roleCodes
     *
     * @throws ModelNotFoundException
     * @throws ValidationException for an ended placement
     */
    public function changeRoles(Organization $organization, int $placementId, array $roleCodes): BuildingMembership
    {
        $placement = $this->find($organization, $placementId);
        if ($placement->status !== 'active') {
            throw ValidationException::withMessages(['roles' => __('tenancy.placement_ended')]);
        }

        $this->syncRoles($placement, $roleCodes);

        return $placement;
    }

    /**
     * @throws ModelNotFoundException
     * @throws ValidationException for an ended placement
     */
    public function end(Organization $organization, int $placementId): BuildingMembership
    {
        $placement = $this->find($organization, $placementId);
        if ($placement->status === 'revoked') {
            throw ValidationException::withMessages(['status' => __('tenancy.placement_ended')]);
        }

        $this->write($placement, ['status' => 'revoked', 'valid_to' => DB::raw('clock_timestamp()')]);

        return $placement->refresh();
    }

    private function find(Organization $organization, int $placementId): BuildingMembership
    {
        $placement = BuildingMembership::query()
            ->whereKey($placementId)
            ->whereIn('organization_membership_id', OrganizationMembership::query()->select('id')->where('organization_id', $organization->id))
            ->first();

        if ($placement === null || Gate::denies('update', $placement)) {
            throw (new ModelNotFoundException)->setModel(BuildingMembership::class);
        }

        return $placement;
    }

    /**
     * Writes the placement with the database's own clock: a placement made
     * earlier in the same transaction starts at now(), and its end must come
     * after its start.
     *
     * @param  array<string, mixed>  $values
     */
    private function write(BuildingMembership $placement, array $values): void
    {
        DB::table('building_memberships')->where('id', $placement->id)->update($values);
    }

    /**
     * @param  list<string>  $roleCodes
     */
    private function syncRoles(BuildingMembership $placement, array $roleCodes): void
    {
        $wanted = DB::table('roles')->where('scope', 'building')->whereIn('code', $roleCodes)->pluck('id')->all();
        $held = DB::table('building_membership_roles')->where('building_membership_id', $placement->id)->pluck('role_id')->all();

        DB::table('building_membership_roles')
            ->where('building_membership_id', $placement->id)
            ->whereNotIn('role_id', $wanted)
            ->delete();
        foreach (array_diff($wanted, $held) as $roleId) {
            DB::table('building_membership_roles')->insert(['building_membership_id' => $placement->id, 'role_id' => $roleId]);
        }
    }
}
