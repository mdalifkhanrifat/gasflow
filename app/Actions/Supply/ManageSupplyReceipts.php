<?php

namespace App\Actions\Supply;

use App\Models\Buildings\Building;
use App\Models\Supply\GasSupplyReceipt;
use App\Services\Lifecycle\StatusRegistry;
use App\Services\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Enters the gas an organization bought for a building it is the vendor of,
 * and moves a receipt on (gas_supply.record; V7.58). The database holds the
 * vendor, date, total and frozen-once-recorded rules too; who may verify or
 * cancel, and that nobody verifies what they recorded, only this class.
 *
 * @phpstan-type Purchase array{supply_no: string, supplier_name: string, supplier_reference?: string|null, supply_date: string, quantity: string|int|float, unit_cost: string|int|float, notes?: string|null}
 */
final class ManageSupplyReceipts
{
    private const string ENTITY = 'gas_supply_receipts';

    public function __construct(
        private readonly StatusRegistry $statuses,
        private readonly TenantContext $tenant,
    ) {}

    /**
     * @param  Purchase  $details  validated by SaveSupplyReceiptRequest
     *
     * @throws ValidationException when the number is taken, or the organization was not the vendor that day
     */
    public function enter(Building $building, array $details): GasSupplyReceipt
    {
        return $this->save($building, new GasSupplyReceipt, $details);
    }

    /**
     * @param  Purchase  $details  validated by SaveSupplyReceiptRequest
     *
     * @throws ValidationException as enter(), and once it is no longer a draft
     */
    public function change(Building $building, GasSupplyReceipt $receipt, array $details): GasSupplyReceipt
    {
        return DB::transaction(function () use ($building, $receipt, $details): GasSupplyReceipt {
            $locked = $this->lock($receipt);
            if ($locked->status !== 'draft') {
                throw ValidationException::withMessages(['receipt' => __('supply.receipt_fixed')]);
            }

            return $this->save($building, $locked, $details);
        });
    }

    /**
     * @throws ValidationException when it may not move there, the reason is missing, or it is one's own to verify
     */
    public function moveTo(Building $building, GasSupplyReceipt $receipt, string $status, ?string $reason): GasSupplyReceipt
    {
        return DB::transaction(function () use ($building, $receipt, $status, $reason): GasSupplyReceipt {
            $locked = $this->lock($receipt);
            if (! $this->statuses->canTransition(self::ENTITY, $locked->status, $status)) {
                throw ValidationException::withMessages(['status' => __('supply.receipt_move_refused')]);
            }
            $permission = $this->statuses->permissionFor(self::ENTITY, $locked->status, $status);
            if ($permission !== null) {
                Gate::authorize($permission, $building);
            }
            if ($status === 'verified' && $locked->recorded_by === auth()->id()) {
                throw ValidationException::withMessages(['status' => __('supply.receipt_own')]);
            }
            if ($reason === null && $this->statuses->requiresReason(self::ENTITY, $locked->status, $status)) {
                throw ValidationException::withMessages(['reason' => __('supply.receipt_reason_needed')]);
            }

            return $locked->transitionTo($status, $reason);
        });
    }

    /**
     * @param  Purchase  $details
     */
    private function save(Building $building, GasSupplyReceipt $receipt, array $details): GasSupplyReceipt
    {
        $vendorId = $this->tenant->organization()?->id;
        $assignment = $building->vendorAssignments()->live()->where('assignment_type', 'gas_vendor')
            ->where('vendor_organization_id', $vendorId)->whereIn('status', ['active', 'ended'])
            ->where('valid_from', '<=', $details['supply_date'])
            ->where(fn ($query) => $query->whereNull('valid_to')->orWhere('valid_to', '>=', $details['supply_date']))
            ->first();
        if ($assignment === null) {
            throw ValidationException::withMessages(['supply_date' => __('supply.not_vendor_then')]);
        }

        $receipt->forceFill([
            'building_id' => $building->id, 'vendor_organization_id' => $vendorId, 'building_vendor_assignment_id' => $assignment->id,
            'supply_no' => $details['supply_no'], 'upstream_supplier_name' => $details['supplier_name'],
            'supplier_reference' => $details['supplier_reference'] ?? null, 'supply_date' => $details['supply_date'],
            'quantity' => $details['quantity'], 'unit_cost' => $details['unit_cost'],
            'total_cost' => DB::scalar('select round(?::numeric * ?::numeric, 2)', [$details['quantity'], $details['unit_cost']]),
            'notes' => $details['notes'] ?? null,
        ]);
        try {
            DB::transaction(fn () => $receipt->save());
        } catch (UniqueConstraintViolationException) {
            // Also a number of another vendor, out of sight here.
            throw ValidationException::withMessages(['supply_no' => __('supply.number_taken')]);
        }

        return $receipt->refresh();
    }

    private function lock(GasSupplyReceipt $receipt): GasSupplyReceipt
    {
        return GasSupplyReceipt::query()->live()->lockForUpdate()->findOrFail($receipt->id);
    }
}
