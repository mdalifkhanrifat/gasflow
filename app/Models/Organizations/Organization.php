<?php

namespace App\Models\Organizations;

use App\Models\Concerns\HasLifecycle;
use App\Models\Concerns\HasPublicId;
use App\Models\Tenancy\OrganizationMembership;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * The tenant: a gas vendor, a building owner or a management company (design
 * 01 §4.1). Every tenant row belongs to one organization, and row-level
 * security shows a request only the rows of its context organization. A user
 * works in an organization through an active membership. URLs and the API use
 * public_id, never id.
 *
 * @property int $id
 * @property string $public_id
 * @property string $code
 * @property string $name
 * @property string $organization_type
 * @property string $default_locale
 * @property string $status pending / active / suspended / closed (status_definitions)
 * @property bool $is_active
 * @property bool $is_deleted
 */
class Organization extends Model
{
    use HasLifecycle, HasPublicId, SoftDeletes;

    /** @return HasMany<OrganizationMembership, $this> */
    public function memberships(): HasMany
    {
        return $this->hasMany(OrganizationMembership::class);
    }

    /**
     * Organizations the user may work in: available (not suspended, closed or
     * deleted) and holding an active, switched-on membership of the user (the
     * same rule the database applies to an access session's organization).
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function workableBy(Builder $query, int $userId): void
    {
        $query->active()->whereHas('memberships', fn (Builder $membership) => $membership
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->active());
    }
}
