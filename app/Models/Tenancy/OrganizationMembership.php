<?php

namespace App\Models\Tenancy;

use App\Models\Authorization\Role;
use App\Models\Concerns\HasLifecycle;
use App\Models\Organizations\Organization;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * A user's place in an organization (design 01 §4.1): invited, active,
 * suspended or revoked. Only an active membership gives the organization
 * context; roles come from membership_roles. History is kept, so a membership
 * is never deleted.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $user_id
 * @property int|null $invited_by
 * @property Carbon|null $joined_at
 * @property Carbon|null $created_at
 * @property string $status invited / active / suspended / revoked (status_definitions)
 */
class OrganizationMembership extends Model
{
    use HasLifecycle;

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The organization roles this membership holds (switched-on rows of
     * membership_roles).
     *
     * @return BelongsToMany<Role, $this>
     */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'membership_roles', 'membership_id', 'role_id')
            ->wherePivot('is_active', true)
            ->wherePivot('is_deleted', false);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['joined_at' => 'datetime'];
    }
}
