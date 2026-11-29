<?php

namespace App\Services\Authorization;

use App\Models\Buildings\Building;
use App\Services\Lifecycle\DatabaseContext;
use App\Services\Tenancy\TenantContext;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Facades\DB;

/**
 * What the signed-in user may do in the request's context (design 01 §12.2,
 * D62): the permission codes of app_current_user_permissions(), the same
 * lookup the database's permission rule asks, so the application and the
 * database agree. The codes are the union of the user's roles: platform
 * roles, roles in the context organization and, for a building (the given
 * one, else the context building), the building roles there. Platform staff
 * switched into an organization only read (D62-4): there only view codes
 * count. Read once per request, building and context.
 */
#[Scoped]
final class Permissions
{
    /** @var array<string, list<string>> */
    private array $codes = [];

    public function __construct(
        private readonly DatabaseContext $database,
        private readonly TenantContext $tenant,
    ) {}

    /**
     * Whether an ability name is a permission code (domain.action).
     */
    public static function isCode(string $ability): bool
    {
        return preg_match('/^[a-z_]+\.[a-z_]+$/', $ability) === 1;
    }

    public function holds(string $code, ?Building $building = null): bool
    {
        return in_array($code, $this->codes($building), true);
    }

    /**
     * @return list<string>
     */
    public function codes(?Building $building = null): array
    {
        $buildingId = ($building ?? $this->tenant->building())?->id;
        $key = implode('|', [$this->database->get('user_id'), $this->database->get('organization_id'), $buildingId]);

        if (! array_key_exists($key, $this->codes)) {
            /** @var list<string> $codes */
            $codes = array_column(
                DB::select('select code from app_current_user_permissions(?) as code order by code', [$buildingId]),
                'code',
            );

            $this->codes[$key] = $this->tenant->isPlatformSwitch()
                ? array_values(array_filter($codes, fn (string $code): bool => str_ends_with($code, '.view')))
                : $codes;
        }

        return $this->codes[$key];
    }
}
