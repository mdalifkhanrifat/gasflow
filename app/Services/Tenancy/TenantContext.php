<?php

namespace App\Services\Tenancy;

use App\Models\Buildings\Building;
use App\Models\Organizations\Organization;
use Illuminate\Container\Attributes\Scoped;

/**
 * The organization and building the current request works in, after the
 * tenancy middleware checked them (design 01 §12.4): the organization from an
 * active membership of the signed-in user, the building from that
 * organization's buildings. Row-level security follows the organization
 * (app.organization_id); the building narrows the work inside it. Platform
 * staff may instead have switched into the organization (validated on the
 * server and audited): still one organization, never a cross-tenant read.
 */
#[Scoped]
final class TenantContext
{
    private ?Organization $organization = null;

    private ?Building $building = null;

    private bool $platformSwitch = false;

    public function organization(): ?Organization
    {
        return $this->organization;
    }

    public function building(): ?Building
    {
        return $this->building;
    }

    /**
     * Whether platform staff switched into the organization (no membership).
     */
    public function isPlatformSwitch(): bool
    {
        return $this->platformSwitch;
    }

    /**
     * Work in an organization (or in none); the building is chosen again.
     */
    public function enterOrganization(?Organization $organization, bool $platformSwitch = false): void
    {
        $this->organization = $organization;
        $this->building = null;
        $this->platformSwitch = $platformSwitch;
    }

    public function enterBuilding(?Building $building): void
    {
        $this->building = $building;
    }
}
