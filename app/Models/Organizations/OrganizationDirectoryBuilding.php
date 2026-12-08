<?php

namespace App\Models\Organizations;

use App\Models\Concerns\IsReadOnly;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A building one organization owns, as the platform's organization directory
 * shows it (D73-4, design V7.39): read from the integrity lookup
 * platform_organization_buildings(), with its running subscription and that
 * subscription's plan, or none (the subscription columns are then null).
 *
 * @property string $public_id
 * @property string $code
 * @property string $name
 * @property ?string $city
 * @property string $status
 * @property Carbon $created_at
 * @property ?string $subscription_status
 * @property ?string $plan_code
 * @property ?string $plan_name
 * @property ?int $plan_version_no
 * @property ?string $billing_interval
 * @property ?Carbon $subscription_starts_at
 * @property ?Carbon $subscription_period_end
 */
final class OrganizationDirectoryBuilding extends Model
{
    use IsReadOnly;

    protected $table = 'organization_directory_buildings';

    protected $primaryKey = 'public_id';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    /**
     * The buildings of the organization with that public id, as a query that
     * can be searched, filtered, sorted and paginated.
     *
     * @return Builder<self>
     */
    public static function of(string $organizationPublicId): Builder
    {
        return self::query()->fromRaw(
            'platform_organization_buildings(?) as organization_directory_buildings',
            [$organizationPublicId],
        );
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
            'plan_version_no' => 'integer',
            'subscription_starts_at' => 'datetime',
            'subscription_period_end' => 'datetime',
        ];
    }
}
