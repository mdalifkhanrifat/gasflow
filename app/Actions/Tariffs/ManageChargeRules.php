<?php

namespace App\Actions\Tariffs;

use App\Models\Billing\BillingSetting;
use App\Models\Buildings\Building;
use App\Models\Tariffs\ChargeRule;
use App\Services\Lifecycle\StatusRegistry;
use App\Services\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Drafts what the request's organization adds to its bills in a building
 * (tariff.manage), starts and ends it (tariff.approve). The database holds the
 * collector, overlap and frozen rules too; who may approve, only this class.
 *
 * @phpstan-type Charge array{charge_code: string, name: string, calculation_type: string, amount: string|int|float, effective_from: string, effective_to?: string|null}
 */
final class ManageChargeRules
{
    private const string ENTITY = 'building_charge_rules';

    public function __construct(
        private readonly StatusRegistry $statuses,
        private readonly TenantContext $tenant,
    ) {}

    /** @param  Charge  $details  validated by SaveChargeRuleRequest */
    public function draft(Building $building, array $details): ChargeRule
    {
        $charge = new ChargeRule;
        $charge->forceFill([
            'building_id' => $building->id, 'organization_id' => $this->tenant->organization()?->id,
            'billing_mode' => BillingSetting::VENDOR_BILLING,
        ]);

        return $this->save($charge, $details);
    }

    /**
     * @param  Charge  $details  validated by SaveChargeRuleRequest
     *
     * @throws ValidationException once it is no longer a draft
     */
    public function change(ChargeRule $charge, array $details): ChargeRule
    {
        return DB::transaction(function () use ($charge, $details): ChargeRule {
            $locked = $this->lock($charge);
            if ($locked->status !== 'draft') {
                throw ValidationException::withMessages(['charge' => __('tariffs.fixed')]);
            }

            return $this->save($locked, $details);
        });
    }

    /**
     * Starting a charge ends the one of the same code the day before.
     *
     * @throws ValidationException when it may not move there, the reason is missing, or a later one of its code is active
     */
    public function moveTo(Building $building, ChargeRule $charge, string $status, ?string $reason): ChargeRule
    {
        return DB::transaction(function () use ($building, $charge, $status, $reason): ChargeRule {
            DB::select('select lock_billing_timeline(?)', [$building->id]);
            $locked = $this->lock($charge);
            if (! $this->statuses->canTransition(self::ENTITY, $locked->status, $status)) {
                throw ValidationException::withMessages(['status' => __('tariffs.move_refused')]);
            }
            $permission = $this->statuses->permissionFor(self::ENTITY, $locked->status, $status);
            if ($permission !== null) {
                Gate::authorize($permission, $building);
            }
            if ($reason === null && $this->statuses->requiresReason(self::ENTITY, $locked->status, $status)) {
                throw ValidationException::withMessages(['reason' => __('tariffs.reason_needed')]);
            }
            if ($status === 'active') {
                $this->endTheOneBefore($building, $locked);
            }

            return $locked->transitionTo($status, $reason);
        });
    }

    /**
     * The last day an active charge is billed, or none again.
     *
     * @throws ValidationException when it is not active, the day is before its first, or another of its code runs then
     */
    public function endOn(Building $building, ChargeRule $charge, ?string $lastDay): ChargeRule
    {
        return DB::transaction(function () use ($building, $charge, $lastDay): ChargeRule {
            DB::select('select lock_billing_timeline(?)', [$building->id]);
            $locked = $this->lock($charge);
            if ($locked->status !== 'active') {
                throw ValidationException::withMessages(['effective_to' => __('tariffs.charge_not_active')]);
            }
            $from = $locked->effective_from->toDateString();
            if ($lastDay !== null && $lastDay < $from) {
                throw ValidationException::withMessages(['effective_to' => __('tariffs.ends_before_start')]);
            }
            $next = $this->others($building, $locked)->where('effective_from', '>', $from)->min('effective_from');
            if (is_string($next) && ($lastDay === null || $lastDay >= $next)) {
                throw ValidationException::withMessages(['effective_to' => __('tariffs.later_charge', ['day' => $next])]);
            }
            $locked->forceFill(['effective_to' => $lastDay])->save();

            return $locked->refresh();
        });
    }

    private function endTheOneBefore(Building $building, ChargeRule $charge): void
    {
        $from = $charge->effective_from->toDateString();
        $until = $charge->effective_to?->toDateString();
        $overlapping = $this->others($building, $charge)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $from))
            ->when($until !== null, fn ($query) => $query->where('effective_from', '<=', $until))
            ->lockForUpdate()->get();
        $later = $overlapping->first(fn (ChargeRule $other): bool => $other->effective_from->toDateString() >= $from);
        if ($later !== null) {
            throw ValidationException::withMessages(['status' => __('tariffs.later_charge', ['day' => $later->effective_from->toDateString()])]);
        }
        foreach ($overlapping as $before) {
            $before->forceFill(['effective_to' => $charge->effective_from->copy()->subDay()->toDateString()])->save();
        }
    }

    /**
     * The other active charges of its code, collector and stream.
     *
     * @return Builder<ChargeRule>
     */
    private function others(Building $building, ChargeRule $charge)
    {
        return $building->chargeRules()->ofOrganization($charge->organization_id)->whereKeyNot($charge->id)
            ->where('billing_mode', $charge->billing_mode)->where('charge_code', $charge->charge_code)->where('status', 'active')->getQuery();
    }

    /** @param  Charge  $details */
    private function save(ChargeRule $charge, array $details): ChargeRule
    {
        $charge->forceFill([
            'charge_code' => $details['charge_code'], 'name' => $details['name'], 'calculation_type' => $details['calculation_type'],
            'amount' => $details['amount'], 'effective_from' => $details['effective_from'], 'effective_to' => $details['effective_to'] ?? null,
        ])->save();

        return $charge->refresh();
    }

    private function lock(ChargeRule $charge): ChargeRule
    {
        return ChargeRule::query()->live()->lockForUpdate()->findOrFail($charge->id);
    }
}
