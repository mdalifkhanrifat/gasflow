<?php

namespace App\Http\Controllers\Tenancy;

use App\Http\Controllers\Controller;
use App\Models\Tenancy\OrganizationMembership;
use App\Services\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

class PlacementCandidateController extends Controller
{
    /**
     * The members a holder of building_membership.assign may place (D71-3):
     * the request's organization's active members, by name and email only,
     * so a building manager places people without membership.view.
     *
     * @return array{data: list<array{id: int, name: string, email: string}>}
     */
    public function index(TenantContext $tenant): array
    {
        $organization = $tenant->organization() ?? throw new AuthorizationException;
        Gate::authorize('building_membership.assign');

        return ['data' => array_values(OrganizationMembership::query()
            ->join('users', 'users.id', '=', 'organization_memberships.user_id')
            ->where('organization_memberships.organization_id', $organization->id)
            ->where('organization_memberships.status', 'active')
            ->orderBy('users.name')
            ->orderBy('organization_memberships.id')
            ->get(['organization_memberships.id', 'users.name', 'users.email'])
            ->map(fn (OrganizationMembership $member): array => [
                'id' => (int) $member->id,
                'name' => (string) $member->getAttribute('name'),
                'email' => (string) $member->getAttribute('email'),
            ])
            ->all())];
    }
}
