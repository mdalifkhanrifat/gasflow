<?php

namespace Database\Seeders;

use App\Actions\Identity\CreateFirstSuperAdmin;
use App\Actions\Organizations\CreateOrganization;
use App\Actions\Subscriptions\ManagePlans;
use App\Actions\Subscriptions\ManagePlanVersions;
use App\Actions\Subscriptions\ManageSubscriptions;
use App\Actions\Tenancy\AcceptInvitation;
use App\Actions\Tenancy\InviteMember;
use App\Actions\Tenancy\ManageBuildingAccess;
use App\Actions\Tenancy\ManageBuildingMembership;
use App\Models\Buildings\Building;
use App\Models\Organizations\Organization;
use App\Models\Subscriptions\PlanVersion;
use App\Models\Subscriptions\SaasPlan;
use App\Models\Subscriptions\SubscriptionBuilding;
use App\Models\Tenancy\OrganizationMembership;
use App\Models\User;
use App\Services\Lifecycle\DatabaseContext;
use App\Services\Tenancy\TenantContext;
use Closure;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Hash;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\RecoveryCode;
use RuntimeException;

/**
 * Demo data for local development (owner decision D53-4, D70); refused
 * anywhere else. Nothing bypasses the database rules: the platform super
 * admin comes from the first-super-admin service (or is already there), and
 * everything else is written by the real users with the application's own
 * actions, each in its organization's context, as the API would: a building
 * owner and a gas vendor with their first admins, staff invited and joined,
 * two buildings, an access grant and building placements. The platform
 * offers the four packages at the demo prices (monthly and yearly, from the
 * month's first day) and subscribes the buildings: Padma Tower A to Supply +
 * Billing (paying), Padma Tower B to Billing Only (on trial).
 *
 * Every demo account signs in with PASSWORD; the accounts whose roles require
 * two-factor sign-in use the authenticator secret TWO_FACTOR_SECRET.
 */
class DemoSeeder extends Seeder
{
    public const string PASSWORD = 'DemoPass!2026';

    public const string TWO_FACTOR_SECRET = 'JBSWY3DPEHPK3PXP';

    public const string SUPER_ADMIN = 'demo-super@gasflow.local';

    /**
     * Monthly price of each package in BDT: the mockup's SaaS invoices
     * (System + Billing, which it does not show, between them). A year costs
     * ten months.
     */
    public const array PLAN_PRICES = [
        'SYSTEM_SUPPLY_BILLING' => 8000,
        'SUPPLY_BILLING' => 5000,
        'SYSTEM_BILLING' => 4000,
        'BILLING_ONLY' => 2500,
    ];

    public const int TRIAL_DAYS = 14;

    public function __construct(
        private readonly DatabaseContext $database,
        private readonly TenantContext $tenant,
    ) {}

    public function run(
        CreateOrganization $createOrganization,
        InviteMember $invite,
        AcceptInvitation $accept,
        ManageBuildingAccess $access,
        ManageBuildingMembership $placements,
        ManagePlans $plans,
        ManagePlanVersions $versions,
        ManageSubscriptions $subscriptions,
    ): void {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('The demo data is for local development only.');
        }
        if (User::idForEmail('demo-owner@gasflow.local') !== null) {
            $this->command?->info('The demo data is already there.');

            return;
        }

        $super = $this->superAdmin();

        [$owner, $ownerAdmin] = $this->organization($createOrganization, $accept, $super, [
            'name' => 'Padma Properties', 'code' => 'DEMO-PADMA', 'organization_type' => 'building_owner',
        ], 'demo-owner@gasflow.local', 'Nasrin Owner');
        [$vendor, $vendorAdmin] = $this->organization($createOrganization, $accept, $super, [
            'name' => 'Meghna Gas Services', 'code' => 'DEMO-MEGHNA', 'organization_type' => 'gas_vendor',
        ], 'demo-vendor@gasflow.local', 'Farhan Vendor');

        $caretaker = $this->member($invite, $accept, $owner, $ownerAdmin, 'demo-caretaker@gasflow.local', 'Jamal Caretaker', []);
        $reader = $this->member($invite, $accept, $vendor, $vendorAdmin, 'demo-reader@gasflow.local', 'Sumi Reader', ['organization.vendor_staff']);

        [$towerA, $towerB] = $this->as($ownerAdmin, $owner, fn (): array => [
            $this->building($owner, 'PTA', 'Padma Tower A'),
            $this->building($owner, 'PTB', 'Padma Tower B'),
        ]);

        $this->as($ownerAdmin, $owner, function () use ($access, $placements, $owner, $vendor, $towerA, $towerB, $caretaker): void {
            $access->grant($owner, $towerA->public_id, $vendor->public_id, 'gas_vendor', Date::today()->toDateString(), null);
            $placements->assign($owner, $towerA->public_id, $caretaker->id, ['building.caretaker']);
            $placements->assign($owner, $towerB->public_id, $caretaker->id, ['building.caretaker']);
        });
        $this->as($vendorAdmin, $vendor, fn () => $placements->assign($vendor, $towerA->public_id, $reader->id, ['building.manager']));

        $this->as($super, null, function () use ($plans, $versions, $subscriptions, $towerA, $towerB): void {
            $monthly = $this->offerPlans($plans, $versions);
            $subscriptions->subscribe($this->subscriptionBuilding($towerA), $monthly['SUPPLY_BILLING'], skipTrial: true);
            $subscriptions->subscribe($this->subscriptionBuilding($towerB), $monthly['BILLING_ONLY']);
        });

        $this->command?->info('Demo data written. Sign in as demo-owner@, demo-vendor@ or demo-super@gasflow.local (two-factor), or demo-caretaker@ / demo-reader@gasflow.local, with the password '.self::PASSWORD.'.');
    }

    /**
     * The demo super admin: there already, or made as the first one.
     */
    private function superAdmin(): User
    {
        $id = User::idForEmail(self::SUPER_ADMIN);
        if ($id === null) {
            try {
                $id = app(CreateFirstSuperAdmin::class)->handle(self::SUPER_ADMIN, 'Demo Super Admin', Hash::make(self::PASSWORD))->id;
            } catch (RuntimeException $exception) {
                throw new RuntimeException('This database already has a platform super admin: run the demo on a fresh database (make demo).', previous: $exception);
            }
        }

        $user = $this->as(null, null, fn (): User => User::query()->whereKey($id)->firstOrFail(), $id);
        $this->turnOnTwoFactor($user);

        return $user;
    }

    /**
     * An organization made by the super admin with its first admin, who joins.
     *
     * @param  array<string, string>  $profile
     * @return array{Organization, User}
     */
    private function organization(CreateOrganization $create, AcceptInvitation $accept, User $super, array $profile, string $adminEmail, string $adminName): array
    {
        $organization = $this->as($super, null, fn (): Organization => $create->handle($profile, $adminEmail, $adminName));
        $admin = $this->join($accept, $organization, $adminEmail, $adminName);
        $this->turnOnTwoFactor($admin);

        return [$organization, $admin];
    }

    /**
     * A person invited by the organization's admin, who joins; their membership.
     *
     * @param  list<string>  $roles
     */
    private function member(InviteMember $invite, AcceptInvitation $accept, Organization $organization, User $admin, string $email, string $name, array $roles): OrganizationMembership
    {
        $this->as($admin, $organization, fn () => $invite->handle($organization, $email, $name, $roles));
        $user = $this->join($accept, $organization, $email, $name);

        return $this->as($user, $organization, fn (): OrganizationMembership => OrganizationMembership::query()
            ->where('organization_id', $organization->id)
            ->where('user_id', $user->id)
            ->firstOrFail());
    }

    /**
     * The invitee accepts with their name and the demo password, as the link would.
     */
    private function join(AcceptInvitation $accept, Organization $organization, string $email, string $name): User
    {
        $userId = User::idForEmail($email) ?? throw new RuntimeException("No invited user {$email}.");
        $membershipId = $this->as(null, $organization, fn (): int => (int) OrganizationMembership::query()
            ->where('organization_id', $organization->id)
            ->where('user_id', $userId)
            ->value('id'), $userId);

        return $accept->handle($membershipId, $userId, null, [
            'name' => $name, 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD,
        ]);
    }

    private function building(Organization $owner, string $code, string $name): Building
    {
        $building = new Building;
        $building->forceFill(['tenant_organization_id' => $owner->id, 'code' => $code, 'name' => $name])->save();

        return $building;
    }

    /**
     * Each package offered monthly and yearly at its demo price, with its
     * default features; the monthly versions by plan code.
     *
     * @return array<string, PlanVersion>
     */
    private function offerPlans(ManagePlans $plans, ManagePlanVersions $versions): array
    {
        $from = Date::today()->startOfMonth()->toDateString();
        $monthly = [];

        foreach (self::PLAN_PRICES as $code => $price) {
            $plan = SaasPlan::query()->where('code', $code)->firstOrFail();
            if ($plan->status === 'draft') {
                $plans->moveTo($plan, 'active');
            }
            foreach (['monthly' => $price, 'yearly' => $price * 10] as $interval => $intervalPrice) {
                $version = $versions->open($plan, [
                    'billing_interval' => $interval, 'effective_from' => $from, 'copy_from' => 'template',
                    'price' => $intervalPrice, 'currency' => 'BDT', 'trial_days' => self::TRIAL_DAYS,
                ]);
                $versions->moveTo($version, 'active');
                $monthly[$code] ??= $version;
            }
        }

        return $monthly;
    }

    private function subscriptionBuilding(Building $building): SubscriptionBuilding
    {
        return SubscriptionBuilding::findByPublicId($building->public_id)
            ?? throw new RuntimeException("The platform cannot see building {$building->code}.");
    }

    /**
     * Two-factor sign-in with the demo secret, written by the user themselves.
     */
    private function turnOnTwoFactor(User $user): void
    {
        $encrypter = Fortify::currentEncrypter();
        $codes = array_map(fn (): string => RecoveryCode::generate(), range(1, 8));

        $this->as($user, null, fn () => $user->forceFill([
            'two_factor_secret' => $encrypter->encrypt(self::TWO_FACTOR_SECRET),
            'two_factor_recovery_codes' => $encrypter->encrypt(json_encode($codes, JSON_THROW_ON_ERROR)),
            'two_factor_confirmed_at' => Date::now(),
        ])->save());
    }

    /**
     * Runs a step as a user (signed in for the gates) in an organization's
     * context, like a request; $userId names a user before their model is read.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    private function as(?User $user, ?Organization $organization, Closure $callback, ?int $userId = null): mixed
    {
        if ($user !== null) {
            Auth::guard('web')->setUser($user);
        }
        $this->tenant->enterOrganization($organization);
        $this->tenant->enterBuilding(null);

        return $this->database->run(['user_id' => $user->id ?? $userId, 'organization_id' => $organization?->id], $callback);
    }
}
