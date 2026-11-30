<?php

namespace App\Actions\Tenancy;

use App\Models\Organizations\Organization;
use App\Models\Tenancy\OrganizationMembership;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Changes a member of the request's organization: their status
 * (membership.update, along the membership transitions) or their roles
 * (membership.assign_role). Another organization's membership gets the
 * answer of an unknown one; nobody changes their own membership here, so an
 * admin cannot lock themselves out.
 */
final class ManageMembership
{
    /**
     * @throws ModelNotFoundException
     * @throws ValidationException for the user's own membership
     */
    public function changeStatus(Organization $organization, int $membershipId, int $actorId, string $status): OrganizationMembership
    {
        $membership = $this->find($organization, $membershipId, 'update', $actorId);
        $membership->forceFill(['status' => $status])->save();

        return $membership;
    }

    /**
     * @param  list<string>  $roleCodes
     *
     * @throws ModelNotFoundException
     * @throws ValidationException for the user's own membership
     */
    public function assignRoles(Organization $organization, int $membershipId, int $actorId, array $roleCodes): OrganizationMembership
    {
        $membership = $this->find($organization, $membershipId, 'assignRole', $actorId);
        $wanted = DB::table('roles')->where('scope', 'organization')->whereIn('code', $roleCodes)->pluck('id')->all();
        $held = DB::table('membership_roles')->where('membership_id', $membership->id)->pluck('role_id')->all();

        DB::table('membership_roles')
            ->where('membership_id', $membership->id)
            ->whereNotIn('role_id', $wanted)
            ->delete();
        foreach (array_diff($wanted, $held) as $roleId) {
            DB::table('membership_roles')->insert(['membership_id' => $membership->id, 'role_id' => $roleId]);
        }

        return $membership;
    }

    private function find(Organization $organization, int $membershipId, string $ability, int $actorId): OrganizationMembership
    {
        $membership = OrganizationMembership::query()
            ->whereKey($membershipId)
            ->where('organization_id', $organization->id)
            ->first();

        if ($membership === null || Gate::denies($ability, $membership)) {
            throw (new ModelNotFoundException)->setModel(OrganizationMembership::class);
        }

        if ($membership->user_id === $actorId) {
            throw ValidationException::withMessages(['membership' => __('tenancy.not_own_membership')]);
        }

        return $membership;
    }
}
