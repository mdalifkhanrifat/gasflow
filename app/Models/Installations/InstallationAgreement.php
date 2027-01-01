<?php

namespace App\Models\Installations;

use App\Models\Buildings\Building;
use App\Models\Buildings\Flat;
use App\Models\Concerns\HasLifecycle;
use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What a customer pays a gas vendor for the installation in a flat, in equal
 * monthly parts on the bills (V7.68). Its terms are fixed once it is active.
 * Reached through its building: BuildingPolicy::viewBilling(). Written by
 * ManageInstallationAgreements.
 *
 * @property int $id
 * @property int $building_id
 * @property int $organization_id the gas vendor that collects it
 * @property int $flat_id
 * @property int $customer_id
 * @property string $customer_name_snapshot filled in by the database
 * @property string $agreement_no unique within the vendor
 * @property string $description
 * @property string $principal_amount
 * @property string $currency
 * @property int $installment_count
 * @property Carbon $start_date the day the first part is due
 * @property string $status draft / active / completed / defaulted / cancelled (status_definitions)
 * @property Carbon|null $approved_at filled in by the database, as approved_by
 * @property Carbon|null $created_at
 * @property string|null $vendor_name with amounts(), as the next three
 * @property string|null $billed_amount
 * @property string|null $scheduled_amount
 * @property string|null $waived_amount
 * @property string|null $direct_amount paid without a bill
 * @property Flat|null $flat
 * @property User|null $author null when the reader may not see them, as the approver
 * @property User|null $approver
 */
class InstallationAgreement extends Model
{
    use HasLifecycle;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['start_date' => 'date', 'approved_at' => 'datetime'];
    }

    /**
     * Those the organization may read in the building: every vendor's for the
     * building's owner, its own for a vendor.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function readableIn(Builder $query, Building $building, ?int $organizationId): void
    {
        $query->live()->where('building_id', $building->id)
            ->when($building->tenant_organization_id !== $organizationId, fn (Builder $own) => $own->where('organization_id', $organizationId));
    }

    /**
     * Those the organization collects in the building: what it may change.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function collectedBy(Builder $query, Building $building, ?int $organizationId): void
    {
        $query->live()->where('building_id', $building->id)->where('organization_id', $organizationId);
    }

    /**
     * With its vendor's name and what is on issued bills, paid without one,
     * neither billed nor paid yet, and waived.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function amounts(Builder $query): void
    {
        $query->addSelect(['installation_agreements.*', DB::raw('(select v.name from gas_vendor_directory() v where v.id = installation_agreements.organization_id) as vendor_name')])
            ->withSum(['installments as billed_amount' => fn (Builder $part) => $part->whereNotIn('status', ['scheduled', 'waived'])->whereNotNull('invoice_line_id')], 'amount')
            ->withSum(['installments as direct_amount' => fn (Builder $part) => $part->whereNull('invoice_line_id')], 'paid_amount')
            ->withSum(['installments as scheduled_amount' => fn (Builder $part) => $part->where(fn (Builder $open) => $open->where('status', 'scheduled')
                ->orWhere(fn (Builder $begun) => $begun->where('status', 'partially_paid')->whereNull('invoice_line_id')))], DB::raw('amount - paid_amount'))
            ->withSum(['installments as waived_amount' => fn (Builder $part) => $part->where('status', 'waived')], 'amount');
    }

    /** @return BelongsTo<Flat, $this> */
    public function flat(): BelongsTo
    {
        return $this->belongsTo(Flat::class);
    }

    /** @return HasMany<Installment, $this> */
    public function installments(): HasMany
    {
        return $this->hasMany(Installment::class)->where('is_deleted', false)->orderBy('installment_no');
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
