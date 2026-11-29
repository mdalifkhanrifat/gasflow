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
 * request, and every request checks it again.
 */
final class ChooseOrganization
{
    /**
     * @throws ValidationException when the user cannot work in it
     */
    public function handle(int $userId, string $publicId, Session $session): Organization
    {
        $organization = Organization::query()->workableBy($userId)->where('public_id', $publicId)->first();

        if ($organization === null) {
            throw ValidationException::withMessages(['organization' => __('tenancy.organization_unavailable')]);
        }

        TenantChoice::from($session)->inOrganization($organization->id)->keepIn($session);

        return $organization;
    }
}
