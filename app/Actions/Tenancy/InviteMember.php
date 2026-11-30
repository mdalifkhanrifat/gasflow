<?php

namespace App\Actions\Tenancy;

use App\Models\Organizations\Organization;
use App\Models\Tenancy\OrganizationMembership;
use App\Models\User;
use App\Notifications\Tenancy\MembershipInvitation;
use App\Services\Lifecycle\DatabaseContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Invites a person into an organization by email (D64-1, D65): an unknown
 * email becomes an invited user with an unusable password (they choose
 * their own from the link); the membership starts invited with its roles and
 * its inviter from the request; the email carries a signed link. Written in
 * the organization's context, so the database checks membership.invite and
 * membership.assign_role (or, for an organization without an admin, the
 * super admin's bootstrap). Inviting someone again while invited only sends
 * a new link; a member or a removed member is not invited again.
 */
final class InviteMember
{
    public function __construct(private readonly DatabaseContext $database) {}

    /**
     * @param  list<string>  $roleCodes  organization roles
     *
     * @throws ValidationException when the email already belongs to a member or a removed member
     */
    public function handle(Organization $organization, string $email, ?string $name, array $roleCodes): OrganizationMembership
    {
        $email = mb_strtolower(trim($email));

        $membership = $this->database->temporarily(['organization_id' => $organization->id], function () use ($organization, $email, $name, $roleCodes): OrganizationMembership {
            $userId = User::idForEmail($email) ?? $this->newInvitedUser($email, $name);

            $existing = OrganizationMembership::query()
                ->where('organization_id', $organization->id)
                ->where('user_id', $userId)
                ->first();

            if ($existing !== null && $existing->status !== 'invited') {
                throw ValidationException::withMessages(['email' => __('tenancy.already_member')]);
            }

            return $existing ?? $this->newMembership($organization, $userId, $roleCodes);
        });

        $this->notify($membership, $organization);

        return $membership;
    }

    /**
     * Sends a new link for an invitation of the organization that is still
     * open (no database write; the old link keeps its own expiry).
     *
     * @throws ModelNotFoundException for any other membership, the same as an unknown one
     */
    public function resend(int $membershipId, Organization $organization): void
    {
        $membership = OrganizationMembership::query()
            ->whereKey($membershipId)
            ->where('organization_id', $organization->id)
            ->where('status', 'invited')
            ->first() ?? throw (new ModelNotFoundException)->setModel(OrganizationMembership::class);

        $this->notify($membership, $organization);
    }

    private function newInvitedUser(string $email, ?string $name): int
    {
        $user = new User;
        $user->forceFill([
            'name' => $name ?? Str::before($email, '@'),
            'email' => $email,
            'password' => Str::password(40),
            'status' => 'invited',
            'locale' => App::getLocale(),
        ])->save();

        return $user->id;
    }

    /**
     * @param  list<string>  $roleCodes
     */
    private function newMembership(Organization $organization, int $userId, array $roleCodes): OrganizationMembership
    {
        $membership = new OrganizationMembership;
        $membership->forceFill(['organization_id' => $organization->id, 'user_id' => $userId, 'status' => 'invited'])->save();

        foreach ($roleCodes as $code) {
            DB::table('membership_roles')->insert([
                'membership_id' => $membership->id,
                'role_id' => DB::table('roles')->where('code', $code)->where('scope', 'organization')->value('id'),
            ]);
        }

        return $membership;
    }

    /**
     * The invitee is read as themselves (another organization's user is not
     * visible to the inviter), so the email speaks their language.
     */
    private function notify(OrganizationMembership $membership, Organization $organization): void
    {
        $invitee = $this->database->temporarily(['user_id' => $membership->user_id], fn (): User => User::query()->findOrFail($membership->user_id));

        $invitee->notify(new MembershipInvitation($membership, $organization->name));
    }
}
