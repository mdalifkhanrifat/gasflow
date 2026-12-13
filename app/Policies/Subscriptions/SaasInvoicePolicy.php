<?php

namespace App\Policies\Subscriptions;

use App\Models\Subscriptions\SaasInvoice;
use App\Models\User;

/**
 * Whoever reads a subscription reads its invoices (design V7.37).
 */
final class SaasInvoicePolicy
{
    public function view(User $user, SaasInvoice $invoice): bool
    {
        return $user->can('view', $invoice->subscription);
    }
}
