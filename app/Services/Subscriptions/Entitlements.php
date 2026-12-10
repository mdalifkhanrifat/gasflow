<?php

namespace App\Services\Subscriptions;

use App\Models\Buildings\Building;
use App\Services\Licensing\LicenseState;
use App\Services\Tenancy\TenantContext;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Facades\DB;

/**
 * The features the request's context may use (D73-3, design V7.37): what
 * the building's running plan enables (building_features(), the lookup the
 * database's feature rule asks, so the application and the database agree),
 * within what the installation's license allows. For a building (the given
 * one, else the context building) that building's features; without one,
 * those of any building of the organization the user works in, so the menu
 * shows a module some building has (the server checks each building again);
 * outside an organization none. Read once per request and building.
 */
#[Scoped]
final class Entitlements
{
    /** @var array<string, list<string>> */
    private array $codes = [];

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly LicenseState $license,
    ) {}

    public function allows(string $feature, ?Building $building = null): bool
    {
        return in_array($feature, $this->codes($building), true);
    }

    /**
     * @return list<string>
     */
    public function codes(?Building $building = null): array
    {
        $organization = $this->tenant->organization();
        $buildingId = ($building ?? $this->tenant->building())?->id;

        if ($organization === null) {
            return [];
        }

        $key = $organization->id.'|'.$buildingId;

        if (! array_key_exists($key, $this->codes)) {
            $this->codes[$key] = array_values(array_filter(
                $this->planCodes($organization->id, $buildingId),
                fn (string $code): bool => $this->licenseAllows($code),
            ));
        }

        return $this->codes[$key];
    }

    /**
     * @return list<string>
     */
    private function planCodes(int $organizationId, ?int $buildingId): array
    {
        $rows = $buildingId !== null
            ? DB::select('select distinct feature_code from building_features(?) order by feature_code', [$buildingId])
            : DB::select(
                'select distinct f.feature_code
                   from buildings b
                  cross join lateral building_features(b.id) f
                  where b.is_active and not b.is_deleted
                    and organization_can_access_building(?, b.id)
                    and exists (select 1 from app_current_user_permissions(b.id))
                  order by f.feature_code',
                [$organizationId],
            );

        /** @var list<string> */
        return array_column($rows, 'feature_code');
    }

    /**
     * A license that names features allows only those switched on; one that
     * names none (or no verified license, where the read-only lock already
     * governs) leaves the plan to decide.
     */
    private function licenseAllows(string $feature): bool
    {
        $license = $this->license->check()->license;

        return $license === null || $license->features === [] || $license->hasFeature($feature);
    }
}
