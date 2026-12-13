<?php

namespace App\Http\Controllers\Organizations;

use App\Actions\Organizations\UpdateOrganization;
use App\Http\Controllers\Controller;
use App\Http\Requests\Organizations\UpdateOrganizationSettingsRequest;
use App\Http\Resources\Organizations\OrganizationSettingsResource;
use App\Models\Authorization\Role;
use App\Models\Organizations\Organization;
use App\Services\Identity\IdleSessions;
use App\Services\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

/**
 * The Settings page (D73-7): the defaults of the request's organization,
 * edited with organization.update, and the security rules, which are only
 * shown (the idle time gets its own decision, D78-4).
 */
class OrganizationSettingsController extends Controller
{
    public function __construct(private readonly IdleSessions $idleSessions) {}

    public function show(TenantContext $tenant): OrganizationSettingsResource
    {
        Gate::authorize('organization.view');

        return $this->settings($tenant->organization());
    }

    public function update(UpdateOrganizationSettingsRequest $request, TenantContext $tenant, UpdateOrganization $update): OrganizationSettingsResource
    {
        $organization = $tenant->organization() ?? throw new AuthorizationException;

        return $this->settings($update->handle($organization->public_id, $request->validated()));
    }

    /**
     * Platform staff outside an organization have no defaults, only the rules.
     */
    private function settings(?Organization $organization): OrganizationSettingsResource
    {
        /** @var list<string> $mfaRoles */
        $mfaRoles = Role::query()->active()->where('requires_mfa', true)->orderBy('code')->pluck('code')->all();

        return new OrganizationSettingsResource($organization, $this->idleSessions->minutes(), $mfaRoles);
    }
}
