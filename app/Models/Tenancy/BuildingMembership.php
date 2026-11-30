<?php

namespace App\Models\Tenancy;

use App\Models\Authorization\Role;
use App\Models\Buildings\Building;
use App\Models\Concerns\HasLifecycle;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * A member's place in one building (design 01 §12.2) with building roles,
 * which count only there. Seen and written only in the context of the
 * member's organization (V7.34, D68-1); one row per building and membership,
 * ended with revoked and reused when the member is placed there again.
 *
 * @property int $id
 * @property int $building_id
 * @property int $organization_membership_id
 * @property Carbon $valid_from
 * @property Carbon|null $valid_to
 * @property int|null $granted_by
 * @property string $status invited / active / suspended / revoked (status_definitions)
 */
class BuildingMembership extends Model
{
    use HasLifecycle;

    /** @return BelongsTo<Building, $this> */
    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    /** @return BelongsTo<OrganizationMembership, $this> */
    public function membership(): BelongsTo
    {
        return $this->belongsTo(OrganizationMembership::class, 'organization_membership_id');
    }

    /**
     * The building roles held here (switched-on rows of building_membership_roles).
     *
     * @return BelongsToMany<Role, $this>
     */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'building_membership_roles', 'building_membership_id', 'role_id')
            ->wherePivot('is_active', true)
            ->wherePivot('is_deleted', false);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['valid_from' => 'datetime', 'valid_to' => 'datetime'];
    }
}
