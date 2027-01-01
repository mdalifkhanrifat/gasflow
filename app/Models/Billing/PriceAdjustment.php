<?php

namespace App\Models\Billing;

use App\Models\Concerns\HasLifecycle;
use Illuminate\Database\Eloquent\Model;

/**
 * What the admin decided about the difference a back-dated rate makes on an
 * issued gas line (V7.65): pending until the next bill takes it, applied or
 * waived. Its amounts are PostgreSQL's (issued_price_differences()). Reached
 * through its building. Written by SettlePriceDifferences and MoveBills.
 *
 * @property int $id
 * @property int $building_id
 * @property int $tariff_version_id
 * @property int $original_invoice_line_id
 * @property string $difference of the gas alone
 * @property string $charge_difference of the percentage charges that follow it
 * @property int|null $adjustment_invoice_line_id its line on a later bill, once that is approved
 * @property int|null $credit_note_id
 * @property string $status pending / applied / waived (status_definitions)
 */
class PriceAdjustment extends Model
{
    use HasLifecycle;

    protected $table = 'tariff_retro_adjustments';
}
