<?php

namespace App\Http\Resources\Ledger;

use App\Models\Ledger\PostedLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An entry of an account with what it was written for (load it with sources()).
 *
 * @mixin PostedLine
 */
class LedgerEntryResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'day' => $this->journal_date->toDateString(),
            'kind' => $this->kind,
            'reversed' => $this->reversed,
            'number' => $this->number,
            'customer' => $this->customer_name,
            'building' => $this->building_key === null ? null : ['id' => $this->building_key, 'name' => $this->building_name],
            'invoice_id' => $this->invoice_key,
            'payment_id' => $this->payment_key,
            'debit' => $this->debit,
            'credit' => $this->credit,
        ];
    }
}
