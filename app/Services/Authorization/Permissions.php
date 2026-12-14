<?php

namespace App\Services\Authorization;

use App\Models\Buildings\Building;
use App\Models\User;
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
 * switched into an organization only read and give roles (D62-4, D82): there
 * only view codes, membership.assign_role and the platform's own count. Read
 * once per request, building and context.
 */
#[Scoped]
final class Permissions
{
    /** The writes platform staff keep while switched into an organization (D82). */
    private const array SWITCH_WRITES = ['membership.assign_role'];

    /** @var array<string, list<string>> */
    private array $codes = [];

    public function __construct(
        private readonly DatabaseContext $database,
        private readonly TenantContext $tenant,
    ) {}

    /**
     * Whether an ability name is a permission code (domain.action, or more
     * parts such as platform.catalogue.manage).
     */
    public static function isCode(string $ability): bool
    {
        return preg_match('/^[a-z_]+(\.[a-z_]+)+$/', $ability) === 1;
    }

    /**
     * Whether the user is the request's user, the only one these codes are for.
     */
    public function isFor(User $user): bool
    {
        return (string) $user->id === $this->database->get('user_id');
    }

    public function holds(string $code, ?Building $building = null): bool
    {
        return in_array($code, $this->codes($building), true);
    }

    /**
     * Whether the user holds the code in the context organization or in any
     * building they are placed in there, as the database's any-building rule.
     */
    public function holdsInAnyBuilding(string $code): bool
    {
        return $this->holds($code)
            || ((! $this->tenant->isPlatformSwitch() || self::countsInSwitch($code))
                && (bool) DB::scalar('select app_current_user_has_permission_in_any_building(?)', [$code]));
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
                ? array_values(array_filter($codes, fn (string $code): bool => self::countsInSwitch($code)))
                : $codes;
        }

        return $this->codes[$key];
    }

    /**
     * The codes platform staff keep while switched into an organization: the
     * view codes, the few named writes, and the platform's own (to switch on
     * into another one).
     */
    private static function countsInSwitch(string $code): bool
    {
        return str_ends_with($code, '.view')
            || str_starts_with($code, 'platform.')
            || in_array($code, self::SWITCH_WRITES, true);
    }
}
