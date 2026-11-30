<?php

namespace App\Actions\Tenancy;

use App\Models\Tenancy\OrganizationMembership;
use App\Models\User;
use App\Services\Lifecycle\DatabaseContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/**
 * Opens and accepts an invitation from its signed link (D64-1, D65-1). The
 * link names the membership and its user, so both are read as that user
 * before anyone signs in. A new user chooses a name and a password (the link
 * proves the email); an existing user signs in first. Accepting is the
 * invitee's own step (invited -> active), written in the organization's
 * context.
 */
final class AcceptInvitation
{
    public function __construct(private readonly DatabaseContext $database) {}

    /**
     * @throws ModelNotFoundException for an invitation that is not open, the same as an unknown one
     */
    public function open(int $membershipId, int $userId): OrganizationMembership
    {
        $membership = $this->database->temporarily(['user_id' => $userId], fn (): ?OrganizationMembership => OrganizationMembership::query()
            ->with(['organization', 'user'])
            ->whereKey($membershipId)
            ->where('user_id', $userId)
            ->where('status', 'invited')
            ->first());

        if ($membership === null || ! in_array($membership->user?->status, ['invited', 'active'], true)) {
            throw (new ModelNotFoundException)->setModel(OrganizationMembership::class);
        }

        return $membership;
    }

    /**
     * @param  array<string, mixed>  $input  name and password (with confirmation) of a new user
     *
     * @throws AuthorizationException when an existing user is not signed in as themselves
     * @throws ValidationException
     */
    public function handle(int $membershipId, int $userId, ?User $signedIn, array $input): User
    {
        $membership = $this->open($membershipId, $userId);
        $user = $membership->user ?? throw (new ModelNotFoundException)->setModel(OrganizationMembership::class);

        if ($user->status === 'invited') {
            $validated = Validator::make($input, [
                'name' => ['required', 'string', 'max:160'],
                'password' => ['required', 'string', Password::default(), 'confirmed'],
            ])->validate();

            $this->database->temporarily(['user_id' => $user->id], fn () => $user->forceFill([
                'name' => $validated['name'],
                'password' => $validated['password'],
                'status' => 'active',
                'email_verified_at' => $user->email_verified_at ?? Date::now(),
            ])->save());
        } elseif ($signedIn?->id !== $user->id) {
            throw new AuthorizationException(__('tenancy.sign_in_to_accept'));
        }

        $this->database->temporarily(
            ['user_id' => $user->id, 'organization_id' => $membership->organization_id],
            fn () => $membership->forceFill(['status' => 'active', 'joined_at' => Date::now()])->save(),
        );

        return $user;
    }
}
