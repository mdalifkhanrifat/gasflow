<?php

namespace App\Http\Resources\Portal;

use App\Actions\Portal\FindCustomerBills;
use App\Models\Tariffs\TariffVersion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;

/**
 * What one organization billed a customer, as the customer sees it: no id,
 * phone or building. Resolved while the account may be read.
 *
 * @phpstan-import-type BillAccount from FindCustomerBills
 *
 * @property BillAccount $resource
 */
class CustomerBillsResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        ['building' => $building, 'account' => $account, 'bills' => $bills, 'rates' => $rates] = $this->resource;

        return [
            'vendor' => $bills->first()?->gas_vendor_name_snapshot,
            'timezone' => $building->timezone,
            ...Arr::only($account, ['currency', 'billed', 'credited', 'paid', 'balance']),
            'entries' => array_map(fn (array $entry): array => Arr::only($entry, ['kind', 'at', 'no', 'amount', 'balance']), $account['entries']),
            'bills' => GuestInvoiceResource::collection($bills)->resolve($request),
            'rates' => $rates->map(fn (TariffVersion $rate): array => [
                'rate' => $rate->rate,
                'unit' => $rate->unit,
                'effective_from' => $rate->effective_from->toDateString(),
                'effective_to' => $rate->effective_to?->toDateString(),
            ])->values()->all(),
        ];
    }
}
