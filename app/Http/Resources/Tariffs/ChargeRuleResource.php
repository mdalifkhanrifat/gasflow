<?php

namespace App\Http\Resources\Tariffs;

use App\Models\Tariffs\ChargeRule;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What is added to the gas bills, as the API shows it, inside its building.
 *
 * @mixin ChargeRule
 */
class ChargeRuleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'charge_code' => $this->charge_code,
            'name' => $this->name,
            'calculation_type' => $this->calculation_type,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'effective_from' => $this->effective_from->toDateString(),
            'effective_to' => $this->effective_to?->toDateString(),
            'status' => $this->status,
        ];
    }
}
