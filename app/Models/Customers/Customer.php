<?php

namespace App\Models\Customers;

use App\Models\Concerns\HasLifecycle;
use App\Models\Concerns\HasPublicId;
use App\Services\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A customer of an organization: someone who lives in, owns or answers for a
 * flat and gets its bills (design 01 §4.1). It belongs to the organization,
 * not to a building. URLs and the API use public_id, never id.
 *
 * @property int $id
 * @property string $public_id
 * @property int $tenant_organization_id
 * @property int|null $user_id the customer's own login, once they have one
 * @property string $customer_code unique in the organization
 * @property string $full_name
 * @property string|null $phone
 * @property string|null $email
 * @property string|null $address
 * @property string $preferred_locale language of the customer's messages and bills
 * @property string $status active / inactive / blocked (status_definitions)
 * @property bool $is_active
 * @property bool $is_deleted
 * @property Carbon|null $created_at
 */
class Customer extends Model
{
    use HasLifecycle, HasPublicId, SoftDeletes;

    /**
     * A mobile number however it is written, +880 1712-345678 or ০১৭১২৩৪৫৬৭৮,
     * as it is kept: 01712345678.
     */
    public static function mobileNumber(string $written): string
    {
        $digits = str_replace([...mb_str_split('০১২৩৪৫৬৭৮৯'), ' ', '-'], [...range('0', '9'), '', ''], $written);

        return (string) preg_replace('/^(\+|00)?88(?=01)/', '', $digits);
    }

    /**
     * The context organization's customer, or a 404.
     */
    public static function inContext(string $publicId, TenantContext $tenant): self
    {
        $organization = $tenant->organization() ?? throw new AuthorizationException;

        return self::query()->ofOrganization($organization->id)->where('public_id', $publicId)->firstOrFail();
    }

    /**
     * The organization's customers, deleted ones left out.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function ofOrganization(Builder $query, int $organizationId): void
    {
        $query->live()->where('tenant_organization_id', $organizationId);
    }
}
