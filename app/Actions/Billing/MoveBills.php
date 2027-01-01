<?php

namespace App\Actions\Billing;

use App\Models\Billing\BillingCycle;
use App\Models\Billing\Invoice;
use App\Models\Buildings\Building;
use App\Models\Organizations\Organization;
use App\Services\Lifecycle\LifecycleWrite;
use App\Services\Lifecycle\StatusRegistry;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Takes the bills of a month on, whole cycles at a time: approved, issued,
 * locked, back to review or cancelled; the vendor's invoices go with their
 * cycle. One invoice alone is only voided, before it is issued (owner,
 * 2027-01-01). Each move asks for its permission (status_transitions). The
 * database holds the steps and checks the bills again on approval (V7.62).
 */
final class MoveBills
{
    private const string CYCLE = 'billing_cycles';

    private const string INVOICE = 'invoices';

    public function __construct(private readonly StatusRegistry $statuses) {}

    /**
     * @throws ValidationException when the cycle may not move there, or the reason is missing
     */
    public function moveCycle(Building $building, BillingCycle $cycle, Organization $vendor, string $status, ?string $reason): void
    {
        DB::transaction(function () use ($building, $cycle, $vendor, $status, $reason): void {
            DB::select('select lock_billing_timeline(?)', [$building->id]);
            $locked = $building->billingCycles()->ofVendors()->lockForUpdate()->findOrFail($cycle->id);
            $this->allow($building, self::CYCLE, $locked->status, $status, $reason);

            match ($status) {
                'approved' => $this->approve($building, $locked, $vendor),
                'issued' => $this->issue($building, $locked, $vendor),
                'cancelled' => $this->voidAll($building, $locked, $vendor, $reason),
                default => null,
            };
            $locked->transitionTo($status, $reason);
        });
    }

    /**
     * @throws ValidationException once it is issued, or the reason is missing
     */
    public function voidInvoice(Building $building, Invoice $invoice, ?string $reason): void
    {
        DB::transaction(function () use ($building, $invoice, $reason): void {
            DB::select('select lock_billing_timeline(?)', [$building->id]);
            $locked = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            $this->allow($building, self::INVOICE, $locked->status, 'void', $reason);
            $locked->transitionTo('void', $reason);
        });
    }

    private function approve(Building $building, BillingCycle $cycle, Organization $vendor): void
    {
        Gate::authorize('invoice.approve', $building);
        if ($this->standing($cycle, $vendor)->doesntExist()) {
            $this->refuse('status', 'cycle_empty');
        }
        $this->standing($cycle, $vendor)->where('status', 'draft')->update(['status' => 'approved']);
    }

    /**
     * Due at the end of the cycle's due day, or of today when that has passed.
     */
    private function issue(Building $building, BillingCycle $cycle, Organization $vendor): void
    {
        $today = now($building->timezone)->toDateString();
        $dueAt = Carbon::parse(max($cycle->due_on->toDateString(), $today), $building->timezone)->endOfDay()->startOfSecond()->utc();
        if ($this->standing($cycle, $vendor)->where('status', 'approved')->update(['status' => 'issued', 'due_at' => $dueAt]) === 0) {
            $this->refuse('status', 'cycle_empty');
        }
    }

    private function voidAll(Building $building, BillingCycle $cycle, Organization $vendor, ?string $reason): void
    {
        Gate::authorize('invoice.void', $building);
        LifecycleWrite::withReason(DB::connection(), $reason, fn () => $this->standing($cycle, $vendor)->update(['status' => 'void']));
    }

    /** @return HasMany<Invoice, BillingCycle> */
    private function standing(BillingCycle $cycle, Organization $vendor): HasMany
    {
        return $cycle->invoices()->where('gas_vendor_organization_id', $vendor->id)->where('status', '<>', 'void');
    }

    private function allow(Building $building, string $entity, string $from, string $to, ?string $reason): void
    {
        if (! $this->statuses->canTransition($entity, $from, $to)) {
            $this->refuse('status', 'move_refused');
        }
        $permission = $this->statuses->permissionFor($entity, $from, $to);
        if ($permission !== null) {
            Gate::authorize($permission, $building);
        }
        if ($reason === null && $this->statuses->requiresReason($entity, $from, $to)) {
            $this->refuse('reason', 'reason_needed');
        }
    }

    private function refuse(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => __("billing.{$message}")]);
    }
}
