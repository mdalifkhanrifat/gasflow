<?php

namespace App\Actions\Installations;

use App\Models\Buildings\Building;
use App\Models\Buildings\FlatOccupancy;
use App\Models\Installations\InstallationAgreement;
use App\Models\Installations\Installment;
use App\Models\Organizations\Organization;
use App\Services\Billing\BillingSteps;
use App\Services\Lifecycle\LifecycleWrite;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Installation costs that a gas vendor collects in monthly parts (owner,
 * 2027-01-01): drafted with billing.manage for whoever lives in the flat on
 * the first due day, then started, stopped (defaulted: nothing more is
 * billed), cancelled and waived with the permission of each step. The parts
 * are made when it starts, by installation_schedule(); MonthlyBills and
 * MoveBills put them on the bills.
 *
 * @phpstan-type Terms array{flat_id: int, agreement_no: string, description: string, principal_amount: string|int|float, installment_count: int, start_date: string}
 */
final class ManageInstallationAgreements
{
    private const string AGREEMENT = 'installation_agreements';

    private const string INSTALLMENT = 'installation_installments';

    public function __construct(private readonly BillingSteps $steps) {}

    /**
     * @param  Terms  $terms  validated by SaveInstallationAgreementRequest
     *
     * @throws ValidationException when nobody lives there, the number is taken, or the vendor no longer supplies the building
     */
    public function draft(Building $building, Organization $vendor, array $terms): InstallationAgreement
    {
        $agreement = new InstallationAgreement;
        $agreement->forceFill(['building_id' => $building->id, 'organization_id' => $vendor->id]);

        return $this->save($building, $agreement, $terms);
    }

    /**
     * @param  Terms  $terms  validated by SaveInstallationAgreementRequest
     *
     * @throws ValidationException as draft(), and once it is no longer a draft
     */
    public function change(Building $building, InstallationAgreement $agreement, array $terms): InstallationAgreement
    {
        return DB::transaction(function () use ($building, $agreement, $terms): InstallationAgreement {
            $locked = $this->lock($building, $agreement);
            if ($locked->status !== 'draft') {
                $this->steps->refuse('agreement', 'agreement_fixed');
            }

            return $this->save($building, $locked, $terms);
        });
    }

    /**
     * @throws ValidationException when it may not move there, the reason is missing, or a part is on a bill not issued yet
     */
    public function moveTo(Building $building, InstallationAgreement $agreement, string $status, ?string $reason): InstallationAgreement
    {
        return DB::transaction(function () use ($building, $agreement, $status, $reason): InstallationAgreement {
            $locked = $this->lock($building, $agreement);
            $this->steps->allow($building, self::AGREEMENT, $locked->status, $status, $reason);

            match (true) {
                $locked->status === 'draft' && $status === 'active' => $this->schedule($building, $locked),
                $status === 'cancelled' => $this->waiveTheRest($locked, $reason),
                default => null,
            };

            return $locked->transitionTo($status, $reason);
        });
    }

    /**
     * Forgoes one part that is on no bill.
     *
     * @throws ValidationException when it is billed or waived already
     */
    public function waive(Building $building, InstallationAgreement $agreement, Installment $installment, string $reason): void
    {
        DB::transaction(function () use ($building, $agreement, $installment, $reason): void {
            $part = $this->lock($building, $agreement)->installments()->lockForUpdate()->findOrFail($installment->id);
            $this->steps->allow($building, self::INSTALLMENT, $part->status, 'waived', $reason);
            if (Installment::query()->whereKey($part->id)->onBill()->exists()) {
                $this->steps->refuse('status', 'installment_on_bill');
            }
            $part->transitionTo('waived', $reason);
        });
    }

    /** @param  Terms  $terms */
    private function save(Building $building, InstallationAgreement $agreement, array $terms): InstallationAgreement
    {
        $this->checkSupply($building, $agreement, 'flat_id');
        $customerId = FlatOccupancy::query()->live()->where('flat_id', $terms['flat_id'])->where('status', '<>', 'cancelled')
            ->where('valid_from', '<=', $terms['start_date'])
            ->where(fn ($query) => $query->whereNull('valid_to')->orWhere('valid_to', '>=', $terms['start_date']))
            ->orderByDesc('is_primary_contact')->orderByDesc('id')->value('customer_id');
        if ($customerId === null) {
            $this->steps->refuse('flat_id', 'nobody_lives_there');
        }

        $agreement->forceFill([
            'flat_id' => $terms['flat_id'], 'customer_id' => $customerId, 'agreement_no' => $terms['agreement_no'], 'description' => $terms['description'],
            'principal_amount' => $terms['principal_amount'], 'installment_count' => $terms['installment_count'], 'start_date' => $terms['start_date'],
        ]);
        try {
            DB::transaction(fn () => $agreement->save());
        } catch (UniqueConstraintViolationException) {
            $this->steps->refuse('agreement_no', 'agreement_no_taken');
        }

        return $agreement->refresh();
    }

    private function schedule(Building $building, InstallationAgreement $agreement): void
    {
        $this->checkSupply($building, $agreement, 'status');
        // Who left, or never came, since it was drafted.
        if (FlatOccupancy::query()->live()->where('flat_id', $agreement->flat_id)->where('customer_id', $agreement->customer_id)->where('status', '<>', 'cancelled')
            ->where(fn ($query) => $query->whereNull('valid_to')->orWhere('valid_to', '>=', $agreement->start_date->toDateString()))->doesntExist()) {
            $this->steps->refuse('status', 'customer_left');
        }
        DB::insert(<<<'SQL'
            insert into installation_installments (installation_agreement_id, building_id, installment_no, due_date, amount)
            select a.id, a.building_id, s.installment_no, s.due_date, s.amount
              from installation_agreements a cross join lateral installation_schedule(a.principal_amount, a.installment_count, a.start_date) s
             where a.id = ?
            SQL, [$agreement->id]);
    }

    private function waiveTheRest(InstallationAgreement $agreement, ?string $reason): void
    {
        $rest = $agreement->installments()->where('status', 'scheduled');
        if ((clone $rest)->onBill()->exists()) {
            $this->steps->refuse('status', 'installment_on_bill');
        }
        if ($agreement->installments()->where('status', 'partially_paid')->whereNull('invoice_line_id')->exists()) {
            $this->steps->refuse('status', 'installment_partly_paid');
        }
        LifecycleWrite::withReason(DB::connection(), $reason, fn () => $rest->reorder()->update(['status' => 'waived']));
    }

    private function checkSupply(Building $building, InstallationAgreement $agreement, string $field): void
    {
        $today = now($building->timezone)->toDateString();
        if (! DB::scalar("select organization_supplied_building(?, ?, ?, 'infinity')", [$agreement->organization_id, $building->id, $today])) {
            $this->steps->refuse($field, 'not_supplying');
        }
    }

    private function lock(Building $building, InstallationAgreement $agreement): InstallationAgreement
    {
        DB::select('select lock_billing_timeline(?)', [$building->id]);

        return InstallationAgreement::query()->live()->lockForUpdate()->findOrFail($agreement->id);
    }
}
