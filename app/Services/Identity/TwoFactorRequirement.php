<?php

namespace App\Services\Identity;

use App\Models\User;
use App\Services\Lifecycle\DatabaseContext;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Facades\DB;

/**
 * Who must sign in with a second factor (D63 Q2, D58 Q5): a user holding a
 * role marked requires_mfa (platform super admin, organization admin) as an
 * active platform role or in any working membership. Asked through the
 * database lookup app_current_user_requires_mfa(), once per request and user.
 */
#[Scoped]
final class TwoFactorRequirement
{
    /** @var array<int, bool> */
    private array $required = [];

    public function __construct(private readonly DatabaseContext $database) {}

    public function appliesTo(User $user): bool
    {
        return $this->required[$user->id] ??= (bool) $this->database->temporarily(
            ['user_id' => $user->id],
            fn (): mixed => DB::scalar('select app_current_user_requires_mfa()'),
        );
    }

    /**
     * Whether the user must still set up two-factor before working.
     */
    public function blocks(User $user): bool
    {
        return ! $user->hasEnabledTwoFactorAuthentication() && $this->appliesTo($user);
    }
}
