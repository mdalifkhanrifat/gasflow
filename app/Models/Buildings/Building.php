<?php

namespace App\Models\Buildings;

use App\Models\Concerns\HasLifecycle;
use App\Models\Concerns\HasPublicId;
use App\Models\Organizations\Organization;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * An apartment building (design 01 §4.1). Owned by its tenant organization;
 * other organizations work in it through an active access grant. Row-level
 * security shows a request only the buildings its context organization may
 * access. URLs and the API use public_id, never id.
 *
 * @property int $id
 * @property string $public_id
 * @property int $tenant_organization_id
 * @property string $code
 * @property string $name
 * @property string $status draft / active / suspended / archived (status_definitions)
 * @property bool $is_active
 * @property bool $is_deleted
 */
class Building extends Model
{
    use HasLifecycle, HasPublicId, SoftDeletes;

    /** @return BelongsTo<Organization, $this> */
    public function tenantOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'tenant_organization_id');
    }

    /**
     * Buildings the organization may work in: its own, or under an active
     * grant in force today (the database rule organization_can_access_building()).
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function accessibleBy(Builder $query, int $organizationId): void
    {
        $query->whereRaw('organization_can_access_building(?, buildings.id)', [$organizationId]);
    }
}
