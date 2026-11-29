<?php

namespace App\Actions\Tenancy;

use App\Models\Organizations\Organization;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Contracts\Session\Session;
use Illuminate\Validation\ValidationException;

/**
 * A signed-in user chooses the organization to work in. Only one they hold an
 * active membership of, and that is available; any other answers the same
 * way, whether it exists or not. The choice takes effect from the next
 * request, and every request checks it again. A platform staff switch ends
 * first (audited).
 */
final class ChooseOrganization
{
    public function __construct(private readonly LeaveOrganizationSwitch $leave) {}

    /**
     * @throws ValidationException when the user cannot work in it
     */
    public function handle(int $userId, string $publicId, ?string $ipAddress, ?string $userAgent, Session $session): Organization
    {
        $organization = Organization::query()->workableBy($userId)->where('public_id', $publicId)->first();

        if ($organization === null) {
            throw ValidationException::withMessages(['organization' => __('tenancy.organization_unavailable')]);
        }

        $this->leave->handle($ipAddress, $userAgent, $session);
        TenantChoice::from($session)->inOrganization($organization->id)->keepIn($session);

        return $organization;
    }
}
