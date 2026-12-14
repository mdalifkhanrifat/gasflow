<?php

namespace App\Actions\Tenancy;

use App\Actions\Audit\RecordAuditEntry;
use App\Models\Organizations\Organization;
use App\Services\Lifecycle\DatabaseContext;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Platform staff switch into one organization (D58 Q4, D61-2, D62-3): only
 * with the permission platform.organization_switch and an active platform
 * role, checked by the database lookup; anyone else, or an unknown or deleted
 * organization, gets the same answer. Inside, staff only read and give roles
 * (D62-4, D82). The switch is kept in the server session, written to the
 * organization's audit trail and, from the next request on, sets the context
 * and the access session's organization.
 * One organization at a time: entering another first leaves the current one.
 */
final class SwitchIntoOrganization
{
    public const string AUDIT_ACTION = 'platform.organization_switch';

    public function __construct(
        private readonly LeaveOrganizationSwitch $leave,
        private readonly RecordAuditEntry $audit,
        private readonly DatabaseContext $database,
    ) {}

    /**
     * @throws ValidationException without a platform role, or for an organization staff cannot enter
     */
    public function handle(string $publicId, ?string $ipAddress, ?string $userAgent, Session $session): Organization
    {
        $organizationId = Gate::allows('platform.organization_switch') ? Organization::idForPlatformSwitch($publicId) : null;

        if ($organizationId === null) {
            throw ValidationException::withMessages(['organization' => __('tenancy.organization_unavailable')]);
        }

        if (TenantChoice::from($session)->switchedInto !== $publicId) {
            $this->leave->handle($ipAddress, $userAgent, $session);
            $this->audit->handle($organizationId, self::AUDIT_ACTION, 'organization', $organizationId, $ipAddress, $userAgent);
            TenantChoice::platformSwitch($organizationId, $publicId)->keepIn($session);
        }

        return $this->database->temporarily(
            ['organization_id' => $organizationId],
            fn () => Organization::query()->findOrFail($organizationId),
        );
    }
}
