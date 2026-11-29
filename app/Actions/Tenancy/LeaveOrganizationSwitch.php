<?php

namespace App\Actions\Tenancy;

use App\Actions\Audit\RecordAuditEntry;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Contracts\Session\Session;

/**
 * Platform staff leave the organization they switched into: written to its
 * audit trail, and from the next request on the user works in their own
 * organizations again. Nothing happens without a switch.
 */
final class LeaveOrganizationSwitch
{
    public const string AUDIT_ACTION = 'platform.organization_leave';

    public function __construct(private readonly RecordAuditEntry $audit) {}

    public function handle(?string $ipAddress, ?string $userAgent, Session $session): void
    {
        $choice = TenantChoice::from($session);

        if (! $choice->isPlatformSwitch() || $choice->organizationId === null) {
            return;
        }

        $this->audit->handle($choice->organizationId, self::AUDIT_ACTION, 'organization', $choice->organizationId, $ipAddress, $userAgent);
        new TenantChoice()->keepIn($session);
    }
}
