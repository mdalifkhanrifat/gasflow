<?php

namespace App\Models\Billing;

use App\Models\Concerns\HasLifecycle;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of an invoice (V7.62): gas for some days at one rate, a charge, or
 * what a back-dated rate changed on an earlier bill (V7.65), or an installment
 * of an installation agreement (V7.68).
 * Reached only through its invoice. Written by CalculateBills.
 *
 * @property int $id
 * @property int $invoice_id
 * @property string $line_type gas_charge / service_charge / ... (ck_invoice_lines_line_type)
 * @property string $description
 * @property string $quantity
 * @property string|null $unit null: not counted in gas
 * @property string $unit_rate
 * @property string $line_total
 * @property string|null $segment_from gas only, as segment_to and split_method
 * @property string|null $segment_to
 * @property string|null $split_method single_rate / own_meter / main_meter / days
 * @property string $calculation_snapshot JSON
 * @property int|null $adjusts_invoice_line_id the line it corrects
 */
class InvoiceLine extends Model
{
    use HasLifecycle;

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /** The PriceAdjustment this line was made for, as MonthlyBills wrote it. */
    public function retroAdjustmentId(): ?int
    {
        $snapshot = json_decode($this->calculation_snapshot, true);

        return is_array($snapshot) && is_int($snapshot['retro_adjustment_id'] ?? null) ? $snapshot['retro_adjustment_id'] : null;
    }
}
