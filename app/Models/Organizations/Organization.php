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
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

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
 * @property string|null $legal_name
 * @property string|null $registration_no
 * @property string|null $email
 * @property string|null $phone
 * @property string|null $address
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property string $default_locale
 * @property string $location_tracking_policy off / optional / required
 * @property list<string> $customer_messages what its customers are told, as event:channel (CustomerEvent)
 * @property string $status pending / active / suspended / closed (status_definitions)
 * @property bool $is_active
 * @property bool $is_deleted
 */
class Organization extends Model
{
    use HasLifecycle, HasPublicId, SoftDeletes;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['customer_messages' => 'array'];
    }

    /** @return HasMany<OrganizationMembership, $this> */
    public function memberships(): HasMany
    {
        return $this->hasMany(OrganizationMembership::class);
    }

    /**
     * Organizations listed for the user: those they created (the platform
     * super admin's own, D59) and those they are invited to or work in. Never
     * another tenant's (D58 Q4); row-level security agrees.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function listedFor(Builder $query, int $userId): void
    {
        $query->where(fn (Builder $where) => $where
            ->where('created_by', $userId)
            ->orWhereHas('memberships', fn (Builder $membership) => $membership
                ->where('user_id', $userId)
                ->whereIn('status', ['invited', 'active'])));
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

    /**
     * The id of the organization platform staff may switch into: the context
     * user holds an active platform role and the organization is not deleted
     * (any status). Asked through the integrity lookup, because without a
     * context staff cannot see the organization (V7.29).
     */
    public static function idForPlatformSwitch(string $publicId): ?int
    {
        $id = DB::scalar('select platform_switch_organization_id(?)', [$publicId]);

        return is_int($id) ? $id : null;
    }
}
