<?php

namespace App\Actions\Tenancy;

use App\Models\Buildings\Building;
use App\Models\Organizations\Organization;
use App\Models\Tenancy\BuildingAccessGrant;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Gives and revokes another organization's access to a building of the
 * request's organization (design 01 §4.1, V7.34). The grantee is named by
 * its public id (organization_id_for_public_id(), D66-1); a grant is fixed
 * once given, so revoking is final and a new grant is a new row. The
 * database holds the same rules (permission, no overlap, not to oneself,
 * grantor from the request); the checks here answer with field errors.
 */
final class ManageBuildingAccess
{
    /**
     * @throws ValidationException
     */
    public function grant(
        Organization $owner,
        string $buildingPublicId,
        string $granteePublicId,
        string $accessRole,
        string $validFrom,
        ?string $validTo,
    ): BuildingAccessGrant {
        $building = Building::query()
            ->where('public_id', $buildingPublicId)
            ->where('tenant_organization_id', $owner->id)
            ->first() ?? throw ValidationException::withMessages(['building' => __('tenancy.building_unavailable')]);

        $granteeId = DB::scalar('select organization_id_for_public_id(?)', [$granteePublicId]);
        if (! is_int($granteeId)) {
            throw ValidationException::withMessages(['grantee' => __('tenancy.grantee_unknown')]);
        }
        if ($granteeId === $owner->id) {
            throw ValidationException::withMessages(['grantee' => __('tenancy.grantee_is_owner')]);
        }

        $overlaps = BuildingAccessGrant::query()
            ->where('building_id', $building->id)
            ->where('grantee_organization_id', $granteeId)
            ->where('access_role', $accessRole)
            ->whereIn('status', ['pending', 'active'])
            ->whereRaw(
                "daterange(valid_from, CASE WHEN valid_to IS NULL THEN NULL ELSE valid_to + 1 END, '[)')"
                ." && daterange(?::date, CASE WHEN ?::date IS NULL THEN NULL ELSE ?::date + 1 END, '[)')",
                [$validFrom, $validTo, $validTo],
            )
            ->exists();
        if ($overlaps) {
            throw ValidationException::withMessages(['valid_from' => __('tenancy.grant_overlaps')]);
        }

        $grant = new BuildingAccessGrant;
        $grant->forceFill([
            'building_id' => $building->id,
            'building_owner_organization_id' => $owner->id,
            'grantee_organization_id' => $granteeId,
            'access_role' => $accessRole,
            'valid_from' => $validFrom,
            'valid_to' => $validTo,
        ])->save();

        return $grant;
    }

    /**
     * @throws ModelNotFoundException for a grant the organization does not own
     * @throws ValidationException for a grant already ended
     */
    public function revoke(Organization $owner, int $grantId): BuildingAccessGrant
    {
        $grant = BuildingAccessGrant::query()
            ->whereKey($grantId)
            ->where('building_owner_organization_id', $owner->id)
            ->first();

        if ($grant === null || Gate::denies('revoke', $grant)) {
            throw (new ModelNotFoundException)->setModel(BuildingAccessGrant::class);
        }
        if (! in_array($grant->status, ['pending', 'active'], true)) {
            throw ValidationException::withMessages(['status' => __('tenancy.grant_ended')]);
        }

        $grant->forceFill(['status' => 'revoked'])->save();

        return $grant;
    }
}
