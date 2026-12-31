<?php

namespace App\Http\Resources\Identity;

use App\Http\Resources\Organizations\OrganizationResource;
use App\Http\Resources\Tenancy\TenantContextResource;
use App\Models\Organizations\Organization;
use App\Models\User;
use App\Services\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The signed-in user as the app shell needs them: who they are, the
 * organizations they may work in, their platform roles, what they may do in
 * the request's context (the permission codes; navigation only, the server
 * checks every action again), the plan features of that context (menus only;
 * the feature: middleware and the database check again) and that context.
 *
 * @property User $resource
 */
class CurrentUserResource extends JsonResource
{
    /**
     * @param  Collection<int, Organization>  $organizations
     * @param  list<string>  $platformRoles
     * @param  list<string>  $permissions
     * @param  list<string>  $features
     */
    public function __construct(
        User $user,
        private readonly Collection $organizations,
        private readonly array $platformRoles,
        private readonly array $permissions,
        private readonly array $features,
        private readonly TenantContext $tenant,
        private readonly bool $mfaRequired,
        private readonly bool $takesReadings,
        private readonly bool $onlyTakesReadings,
    ) {
        parent::__construct($user);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'user' => [
                'id' => $this->resource->public_id,
                'name' => $this->resource->name,
                'email' => $this->resource->email,
                'phone' => $this->resource->phone,
                'locale' => $this->resource->locale,
                'email_verified' => $this->resource->email_verified_at !== null,
                'mfa_enabled' => $this->resource->mfa_enabled,
                'mfa_required' => $this->mfaRequired,
                'recovery_codes_left' => $this->resource->mfa_enabled ? count($this->resource->recoveryCodes()) : null,
            ],
            'organizations' => OrganizationResource::collection($this->organizations),
            'platform_roles' => $this->platformRoles,
            'permissions' => $this->permissions,
            'features' => $this->features,
            // In any building, so a caretaker finds the way before choosing one.
            'takes_readings' => $this->takesReadings,
            // Their start page is the readings, not the dashboard.
            'only_takes_readings' => $this->onlyTakesReadings,
            'tenancy' => new TenantContextResource($this->tenant),
        ];
    }
}
