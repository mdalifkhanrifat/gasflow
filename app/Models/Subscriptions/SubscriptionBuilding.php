<?php

namespace App\Models\Subscriptions;

use App\Models\Concerns\IsReadOnly;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A building as the platform's subscription work names it (D77, design
 * V7.41): read from the integrity lookup platform_subscription_buildings(),
 * for platform.subscription.view or .manage only; the platform sees no
 * building row outside an organization context.
 *
 * @property int $building_id
 * @property string $public_id
 * @property string $code
 * @property string $name
 * @property ?string $city
 * @property string $timezone
 * @property string $status
 * @property bool $is_deleted
 * @property string $organization_public_id
 * @property string $organization_code
 * @property string $organization_name
 * @property string $organization_status
 */
final class SubscriptionBuilding extends Model
{
    use IsReadOnly;

    protected $table = 'subscription_buildings';

    protected $primaryKey = 'building_id';

    public $incrementing = false;

    public $timestamps = false;

    /**
     * Every building the lookup names, as a query.
     *
     * @return Builder<self>
     */
    public static function listing(): Builder
    {
        return self::query()->fromRaw('platform_subscription_buildings() as subscription_buildings');
    }

    /**
     * The building with that public id, or null when the lookup does not name it.
     */
    public static function findByPublicId(string $publicId): ?self
    {
        return self::listing()->where('public_id', $publicId)->first();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['building_id' => 'integer', 'is_deleted' => 'boolean'];
    }
}
