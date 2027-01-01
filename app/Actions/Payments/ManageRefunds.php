<?php

namespace App\Actions\Payments;

use App\Models\Buildings\Building;
use App\Models\Payments\Payment;
use App\Models\Payments\PaymentMethod;
use App\Models\Payments\Refund;
use App\Services\Billing\BillingSteps;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Gives an advance back (owner, 2027-01-01): asked for with payment.record,
 * approved or rejected and then given with payment.refund. Only what is on no
 * bill can be asked back; a payment given back whole becomes refunded.
 *
 * @phpstan-type Given array{method: string, reference: string|null, given_on: string}
 */
final class ManageRefunds
{
    public function __construct(private readonly BillingSteps $steps) {}

    /**
     * @param  numeric-string  $amount
     *
     * @throws ValidationException when less is left of the payment
     */
    public function request(Payment $payment, string $amount, string $reason): Refund
    {
        return DB::transaction(function () use ($payment, $amount, $reason): Refund {
            $locked = Payment::query()->lockForUpdate()->findOrFail($payment->id);
            /** @var numeric-string $left */
            $left = $locked->status === 'succeeded' ? DB::scalar('select unallocated from payment_balance(?)', [$locked->id]) : '0.00';
            if (bccomp($amount, $left, 2) > 0) {
                $this->steps->refuse('amount', 'refund_above_advance', ['left' => $left]);
            }
            $refund = new Refund;
            $refund->forceFill([
                'payment_id' => $locked->id, 'amount' => $amount, 'reason' => $reason,
                // Its payment is locked here.
                'refund_no' => $locked->payment_no.'/F'.($locked->refunds()->count() + 1),
            ])->save();

            return $refund->refresh();
        });
    }

    /**
     * @throws ValidationException when it was decided already, or the reason is missing
     */
    public function decide(Building $building, Refund $refund, string $status, ?string $reason): void
    {
        DB::transaction(function () use ($building, $refund, $status, $reason): void {
            $locked = Refund::query()->lockForUpdate()->findOrFail($refund->id);
            $this->steps->allow($building, 'refunds', $locked->status, $status, $reason);
            $locked->transitionTo($status, $reason);
        });
    }

    /**
     * @param  Given  $given  validated by MoveRefundRequest
     *
     * @throws ValidationException when it is not approved, or the day or reference is wrong
     */
    public function give(Building $building, Refund $refund, array $given): void
    {
        Gate::authorize('payment.refund', $building);
        DB::transaction(function () use ($building, $refund, $given): void {
            $payment = Payment::query()->lockForUpdate()->findOrFail($refund->payment_id);
            $locked = Refund::query()->lockForUpdate()->findOrFail($refund->id);
            $this->steps->allow($building, 'refunds', $locked->status, 'processing', null);
            if ($given['given_on'] > now($building->timezone)->toDateString()) {
                $this->steps->refuse('given_on', 'received_in_future');
            }
            if ($payment->received_at !== null && $given['given_on'] < $payment->received_at->setTimezone($building->timezone)->toDateString()) {
                $this->steps->refuse('given_on', 'refund_before_payment');
            }
            if ($given['reference'] === null && PaymentMethod::query()->whereKey($given['method'])->whereNotIn('method_type', ['cash', 'other'])->exists()) {
                $this->steps->refuse('reference', 'reference_needed');
            }

            $locked->transitionTo('processing');
            $locked->forceFill(['method' => $given['method'], 'provider_reference' => $given['reference'], 'processed_at' => $building->momentOn($given['given_on'])])->save();
            $locked->transitionTo('completed');
            if (DB::scalar('select refunded_completed = amount from payment_balance(?)', [$payment->id]) === true) {
                $payment->transitionTo('refunded', $locked->reason);
            }
        });
    }
}
