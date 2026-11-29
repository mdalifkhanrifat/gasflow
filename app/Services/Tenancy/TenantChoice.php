<?php

namespace App\Services\Tenancy;

use Illuminate\Contracts\Session\Session;

/**
 * The organization and building a signed-in user last chose, kept in the
 * Laravel session. Only a request for them: every request checks the choice
 * again against the user's memberships (ResolveOrganizationContext) and the
 * organization's buildings (ResolveBuildingContext), so a revoked membership or
 * grant ends it at once. A client never names its organization per request.
 *
 * A platform staff switch also keeps the organization's public id
 * ($switchedInto), checked on every request through the switch lookup.
 */
final readonly class TenantChoice
{
    public const string SESSION_KEY = 'tenancy';

    public function __construct(
        public ?int $organizationId = null,
        public ?int $buildingId = null,
        public ?string $switchedInto = null,
    ) {}

    public static function platformSwitch(int $organizationId, string $publicId): self
    {
        return new self($organizationId, null, $publicId);
    }

    public static function from(Session $session): self
    {
        $value = $session->get(self::SESSION_KEY);

        if (! is_array($value)) {
            return new self;
        }

        $organizationId = $value['organization_id'] ?? null;
        $buildingId = $value['building_id'] ?? null;
        $switchedInto = $value['switched_into'] ?? null;

        return is_int($organizationId)
            ? new self($organizationId, is_int($buildingId) ? $buildingId : null, is_string($switchedInto) ? $switchedInto : null)
            : new self;
    }

    public function keepIn(Session $session): void
    {
        $session->put(self::SESSION_KEY, [
            'organization_id' => $this->organizationId,
            'building_id' => $this->buildingId,
            'switched_into' => $this->switchedInto,
        ]);
    }

    public function isPlatformSwitch(): bool
    {
        return $this->switchedInto !== null;
    }

    /**
     * Another organization through a membership; its building choice does not
     * carry over, and a staff switch ends.
     */
    public function inOrganization(?int $organizationId): self
    {
        return $organizationId === $this->organizationId && ! $this->isPlatformSwitch() ? $this : new self($organizationId);
    }

    public function inBuilding(?int $buildingId): self
    {
        return new self($this->organizationId, $buildingId, $this->switchedInto);
    }
}
