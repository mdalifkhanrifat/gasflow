<?php

namespace App\Actions\Portal;

use App\Models\Billing\Invoice;
use App\Models\Portal\GuestLink;
use App\Services\Billing\BillingSteps;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The link that opens one bill without signing in: made and revoked by who
 * bills it. A new one ends the one before.
 */
final class ManageGuestLinks
{
    private const int DAYS = 30;

    /** More than the days a link lasts: an opening counts once a day. */
    private const int USES = 100;

    public function __construct(private readonly BillingSteps $steps) {}

    /**
     * @return array{GuestLink, string} the link and its token, which is not kept
     *
     * @throws ValidationException when the invoice is not issued
     */
    public function make(Invoice $invoice): array
    {
        return DB::transaction(function () use ($invoice): array {
            $locked = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            if (in_array($locked->status, ['draft', 'approved', 'void'], true)) {
                $this->steps->refuse('link', 'link_not_issued');
            }
            $this->revoke($locked);

            $token = Str::random(43);
            $link = new GuestLink;
            $made = now();
            $link->forceFill(['created_at' => $made, 'expires_at' => $made->copy()->addDays(self::DAYS), 'invoice_id' => $locked->id, 'token_hash' => hash('sha256', $token), 'purpose' => GuestLink::VIEW, 'max_uses' => self::USES])->save();

            return [$link->refresh(), $token];
        });
    }

    public function revoke(Invoice $invoice): void
    {
        GuestLink::query()->where('invoice_id', $invoice->id)->where('status', 'active')
            ->update(['status' => 'revoked', 'revoked_at' => now()]);
    }
}
