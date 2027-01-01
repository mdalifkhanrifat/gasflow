<?php

namespace App\Http\Resources\Installations;

use App\Models\Installations\InstallationAgreement;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An installation agreement as the API shows it, with its installments when
 * they are loaded; people are null to who may not see them.
 *
 * @mixin InstallationAgreement
 */
class InstallationAgreementResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $person = fn (?User $user): ?array => $user === null ? null : ['id' => $user->public_id, 'name' => $user->name];

        return [
            'id' => $this->id,
            'agreement_no' => $this->agreement_no,
            'description' => $this->description,
            'vendor' => $this->vendor_name,
            'flat' => ['id' => $this->flat_id, 'code' => $this->flat?->code],
            'customer' => $this->customer_name_snapshot,
            'principal_amount' => $this->principal_amount,
            'installment_count' => $this->installment_count,
            'start_date' => $this->start_date->toDateString(),
            'status' => $this->status,
            'billed_amount' => $this->billed_amount ?? '0.00',
            'scheduled_amount' => $this->scheduled_amount ?? '0.00',
            'direct_amount' => $this->direct_amount ?? '0.00',
            'waived_amount' => $this->waived_amount ?? '0.00',
            'installments' => InstallmentResource::collection($this->whenLoaded('installments')),
            'created_by' => $person($this->author),
            'created_at' => $this->created_at?->toIso8601String(),
            'approved_by' => $person($this->approver),
            'approved_at' => $this->approved_at?->toIso8601String(),
        ];
    }
}
