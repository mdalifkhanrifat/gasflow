<?php

namespace Tests\Support;

use App\Models\User;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Support\Facades\DB;

/**
 * The readers and writers of the plan catalogue API (Phase 5D-1): platform
 * staff and an organization admin, signed in under row-level security or by
 * the application alone.
 */
final class PlanCatalogueReaders
{
    /** @var array<string, list<bool>> */
    public const array LAYERS = [
        'under row-level security' => [true],
        'by the application alone' => [false],
    ];

    /**
     * A platform super admin (no membership anywhere), with the two-factor the role requires.
     */
    public static function platformStaff(): User
    {
        $user = User::factory()->withTwoFactor()->create();
        DB::table('platform_user_roles')->insert(['user_id' => $user->id, 'role_id' => TestRecords::roleId('platform.super_admin')]);

        return $user;
    }

    /**
     * An organization admin of a new organization, with its id.
     *
     * @return array{User, int}
     */
    public static function organizationAdmin(): array
    {
        $organizationId = TestRecords::organization();
        $admin = User::factory()->withTwoFactor()->create();
        TestRecords::membershipRole(TestRecords::membership($organizationId, $admin->id), 'organization.admin');

        return [$admin, $organizationId];
    }

    /**
     * Signs the user in (in the organization, if given) and, under
     * row-level security, ends the arrange as the runtime role.
     */
    public static function signIn(User $user, bool $rowLevelSecurity = true, ?int $organizationId = null): void
    {
        test()->actingAs($user);
        if ($organizationId !== null) {
            test()->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $organizationId, 'building_id' => null]]);
        }
        if ($rowLevelSecurity) {
            useAppRole();
        }
    }

    /**
     * A new plan (draft unless given), with a default feature template per catalogue feature.
     */
    public static function plan(string $code, string $status = 'draft'): int
    {
        $planId = (int) DB::table('saas_plans')->insertGetId(['code' => $code, 'name' => 'Plan '.$code, 'status' => $status]);
        DB::statement(
            'insert into plan_feature_templates (saas_plan_id, feature_code, enabled) select ?, feature_code, false from feature_catalog',
            [$planId],
        );

        return $planId;
    }

    public static function planId(string $code): int
    {
        return (int) DB::table('saas_plans')->where('code', $code)->value('id');
    }
}
