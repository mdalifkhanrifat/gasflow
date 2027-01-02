<?php

namespace App\Http\Resources\Supply;

use App\Models\Supply\SupplyChange;
use App\Models\Supply\SupplyChangeReading;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A supply change as the API shows it, inside its building. People of
 * another organization have no name there.
 *
 * @mixin SupplyChange
 */
class SupplyChangeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $person = fn (?User $user): ?array => $user === null ? null : ['id' => $user->public_id, 'name' => $user->name];

        return [
            'id' => $this->id,
            'effective_on' => $this->effective_on->toDateString(),
            'reason' => $this->reason,
            'vendor' => ['public_id' => $this->assignment?->vendor_public_id, 'name' => $this->assignment?->vendor_name],
            'supplier_name' => $this->supplier_name,
            'notes' => $this->notes,
            'status' => $this->status,
            'readings' => $this->readings->map(fn (SupplyChangeReading $taken): array => [
                'meter_id' => $taken->meter_id,
                'meter_number' => $taken->meter?->meter_number,
                'meter_type' => $taken->meter?->meter_type,
                'reading' => $taken->reading,
            ])->all(),
            'recorded_by' => $person($this->recorder),
            'verified_by' => $person($this->verifier),
            'verified_at' => $this->verified_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
