<?php

namespace App\Actions\Billing;

use App\Models\Billing\BillingDispute;
use App\Models\Billing\Invoice;
use App\Models\Buildings\Building;
use App\Services\Billing\BillingSteps;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What a customer objects to in an issued invoice, written down by who
 * collects it (billing.manage): one at a time, looked into, and ended once
 * with an answer. Money is given back with a credit note.
 */
final class ManageDisputes
{
    private const array OPEN = ['open', 'investigating'];

    public function __construct(private readonly BillingSteps $steps) {}

    /**
     * @throws ValidationException when the invoice is not issued, or has an open dispute
     */
    public function open(Building $building, Invoice $invoice, string $category, string $description): BillingDispute
    {
        return DB::transaction(function () use ($building, $invoice, $category, $description): BillingDispute {
            $locked = Invoice::query()->where('building_id', $building->id)->lockForUpdate()->findOrFail($invoice->id);
            if (in_array($locked->status, ['draft', 'approved', 'void'], true)) {
                $this->steps->refuse('category', 'not_issued');
            }
            if ($locked->disputes()->whereIn('status', self::OPEN)->exists()) {
                $this->steps->refuse('category', 'dispute_open');
            }

            $dispute = new BillingDispute;
            $dispute->forceFill([
                'building_id' => $building->id, 'invoice_id' => $locked->id, 'customer_id' => $locked->customer_id,
                'category' => $category, 'description' => $description,
                'dispute_no' => $locked->invoice_no.'/D'.($locked->disputes()->count() + 1),
            ])->save();

            return $dispute->refresh();
        });
    }

    /**
     * @throws ValidationException when it may not move there, or the answer is missing
     */
    public function move(Building $building, BillingDispute $dispute, string $status, ?string $resolution): void
    {
        DB::transaction(function () use ($building, $dispute, $status, $resolution): void {
            $locked = BillingDispute::query()->where('building_id', $building->id)->lockForUpdate()->findOrFail($dispute->id);
            $this->steps->allow($building, 'billing_disputes', $locked->status, $status, $resolution);
            if (in_array($status, self::OPEN, true)) {
                $locked->transitionTo($status);

                return;
            }
            if ($resolution === null) {
                $this->steps->refuse('resolution', 'answer_needed');
            }
            $locked->forceFill(['resolution' => $resolution])->transitionTo($status);
        });
    }
}
