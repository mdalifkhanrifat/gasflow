<?php

namespace App\Http\Resources\Tariffs;

use App\Models\Tariffs\TariffVersion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A gas rate as the API shows it, inside its building.
 *
 * @mixin TariffVersion
 */
class TariffResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $approver = $this->approver;

        return [
            'id' => $this->id,
            'version_no' => $this->version_no,
            'name' => $this->name,
            'unit' => $this->unit,
            'rate' => $this->rate,
            'currency' => $this->currency,
            'effective_from' => $this->effective_from->toDateString(),
            'effective_to' => $this->effective_to?->toDateString(),
            'approval_reference' => $this->approval_reference,
            'status' => $this->status,
            'approved_by' => $approver === null ? null : ['id' => $approver->public_id, 'name' => $approver->name],
            'approved_at' => $this->approved_at?->toIso8601String(),
        ];
    }
}
