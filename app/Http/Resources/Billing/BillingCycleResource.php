<?php

namespace App\Http\Resources\Billing;

use App\Models\Billing\BillingCycle;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A billing cycle as the API shows it, inside its building. Its invoices are
 * counted as far as the reader sees them, void ones apart.
 *
 * @mixin BillingCycle
 */
class BillingCycleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'reading_period_id' => $this->reading_period_id,
            'year' => $this->period_year,
            'month' => $this->period_month,
            'starts_on' => $this->starts_on->toDateString(),
            'ends_on' => $this->ends_on->toDateString(),
            'due_on' => $this->due_on->toDateString(),
            'vendor' => $this->vendor_name,
            'status' => $this->status,
            'calculated_at' => $this->generated_at?->toIso8601String(),
            'locked_at' => $this->locked_at?->toIso8601String(),
            'invoices' => (int) $this->invoices_count,
            'total' => $this->invoices_sum_total ?? '0.00',
        ];
    }
}
