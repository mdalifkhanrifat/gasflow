<?php

namespace App\Models\Installations;

use App\Models\Billing\InvoiceLine;
use App\Models\Concerns\HasLifecycle;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * One monthly part of an installation agreement (V7.68): tied to its line
 * when a bill is approved, invoiced when that is issued. A line of a void
 * bill no longer counts. Made by ManageInstallationAgreements, billed by
 * MoveBills.
 *
 * @property int $id
 * @property int $installation_agreement_id
 * @property int $installment_no
 * @property Carbon $due_date
 * @property numeric-string $amount
 * @property numeric-string $paid_amount what its bill's money covers (V7.72), or the payments put on it directly (V7.74)
 * @property bool|null $owed_directly with withOwedDirectly()
 * @property int|null $invoice_line_id
 * @property string $status scheduled / invoiced / partially_paid / paid / overdue / waived (status_definitions)
 * @property InvoiceLine|null $line
 */
class Installment extends Model
{
    use HasLifecycle;

    protected $table = 'installation_installments';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['due_date' => 'date'];
    }

    /**
     * Those on a bill that stands.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function onBill(Builder $query): void
    {
        $query->whereHas('line.invoice', fn (Builder $invoice) => $invoice->where('status', '<>', 'void'));
    }

    /**
     * Those no bill can take, as the customer left or the vendor no longer
     * supplies: paid on their own (V7.74).
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function owedDirectly(Builder $query): void
    {
        $query->whereRaw('installment_owed_directly(installation_installments.id)');
    }

    /** @param  Builder<static>  $query */
    #[Scope]
    protected function withOwedDirectly(Builder $query): void
    {
        $query->addSelect(['installation_installments.*', DB::raw('installment_owed_directly(installation_installments.id) as owed_directly')]);
    }

    /** @return BelongsTo<InstallationAgreement, $this> */
    public function agreement(): BelongsTo
    {
        return $this->belongsTo(InstallationAgreement::class, 'installation_agreement_id');
    }

    /** @return BelongsTo<InvoiceLine, $this> */
    public function line(): BelongsTo
    {
        return $this->belongsTo(InvoiceLine::class, 'invoice_line_id');
    }
}
