<?php

namespace App\Http\Resources\Billing;

use App\Models\Billing\BillingSetting;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * How often a building is billed from a day on, as the API shows it.
 *
 * @mixin BillingSetting
 */
class BillingSettingResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'effective_from' => $this->effective_from->toDateString(),
            'frequency' => $this->frequency,
            'cycle_start_day' => $this->cycle_start_day,
            'second_start_day' => $this->second_start_day,
            'due_after_days' => $this->due_after_days,
        ];
    }
}
