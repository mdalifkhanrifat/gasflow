<?php

namespace App\Policies\Subscriptions;

use App\Models\Subscriptions\PlanVersion;
use App\Models\User;

/**
 * One plan version with its history, which includes its days as a draft:
 * only a catalogue manager reads drafts (D75-7). Offered versions are listed
 * for everyone by SaasPlan::catalogueFor().
 */
final class PlanVersionPolicy
{
    public function view(User $user, PlanVersion $version): bool
    {
        return $user->can('platform.catalogue.manage');
    }
}
