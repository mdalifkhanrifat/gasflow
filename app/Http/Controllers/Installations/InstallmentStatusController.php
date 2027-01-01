<?php

namespace App\Http\Controllers\Installations;

use App\Actions\Installations\ManageInstallationAgreements;
use App\Http\Controllers\Controller;
use App\Http\Requests\Installations\WaiveInstallmentRequest;
use App\Models\Buildings\Building;
use App\Models\Installations\InstallationAgreement;
use App\Services\Tenancy\TenantContext;
use Illuminate\Http\Response;

class InstallmentStatusController extends Controller
{
    /** Waives a part of one of the vendor's own agreements that is on no bill (installation.waive). */
    public function update(WaiveInstallmentRequest $request, string $building, int $agreement, int $installment, TenantContext $tenant, ManageInstallationAgreements $agreements): Response
    {
        $record = Building::allowing('manageBilling', $building);
        $found = InstallationAgreement::query()->collectedBy($record, $tenant->organization()?->id)->findOrFail($agreement);
        $agreements->waive($record, $found, $found->installments()->findOrFail($installment), $request->string('reason')->toString());

        return response()->noContent();
    }
}
