<?php

namespace App\Actions\Organizations;

use App\Actions\Tenancy\InviteMember;
use App\Models\Organizations\Organization;
use App\Services\Licensing\LicenseLimits;

/**
 * The platform super admin creates an organization and invites its first
 * admin in one action (D64-2, D65-2). The database lets the super admin
 * invite into an organization only while it has no invited or active admin,
 * so after this they hold nothing there.
 */
final class CreateOrganization
{
    public function __construct(private readonly InviteMember $invite, private readonly LicenseLimits $limits) {}

    /**
     * @param  array<string, mixed>  $profile  name, code, organization_type, email, phone (validated)
     */
    public function handle(array $profile, string $adminEmail, ?string $adminName): Organization
    {
        $this->limits->ensureRoomFor('organizations');
        $organization = new Organization;
        $organization->forceFill([
            'name' => $profile['name'],
            'code' => $profile['code'],
            'organization_type' => $profile['organization_type'],
            'email' => $profile['email'] ?? null,
            'phone' => $profile['phone'] ?? null,
            'status' => 'active',
        ])->save();

        $this->invite->handle($organization, $adminEmail, $adminName, ['organization.admin']);

        return $organization;
    }
}
