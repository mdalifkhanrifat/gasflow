<?php

namespace App\Actions\Tariffs;

use App\Models\Billing\Invoice;
use App\Models\Buildings\Building;
use App\Models\Tariffs\TariffVersion;
use App\Services\Billing\PriceDifferences;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use stdClass;

/**
 * What approving a drafted rate would change on bills that are already out
 * (tariff.approve): it is approved, asked and undone, so the answer is
 * exactly what would happen, a refusal included.
 */
final class TryTariff
{
    public function __construct(private readonly ManageTariffs $tariffs, private readonly PriceDifferences $differences) {}

    /**
     * @return Collection<int, stdClass> as PriceDifferences::open()
     *
     * @throws ValidationException as ManageTariffs::moveTo()
     */
    public function approve(Building $building, TariffVersion $tariff): Collection
    {
        DB::beginTransaction();
        try {
            $this->tariffs->moveTo($building, $tariff, 'approved', null);

            return $this->differences->open($building, Invoice::query()->billedBy($building, $tariff->vendor_organization_id));
        } finally {
            DB::rollBack();
        }
    }
}
