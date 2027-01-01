<?php

namespace App\Models\Billing;

use App\Models\Concerns\HasLifecycle;
use Illuminate\Database\Eloquent\Model;

/**
 * One line of an invoice (V7.62): gas for some days at one rate, or a charge.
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
 */
class InvoiceLine extends Model
{
    use HasLifecycle;
}
