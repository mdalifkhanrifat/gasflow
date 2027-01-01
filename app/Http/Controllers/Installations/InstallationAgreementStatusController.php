<?php

namespace App\Http\Controllers\Installations;

use App\Actions\Installations\ManageInstallationAgreements;
use App\Http\Controllers\Controller;
use App\Http\Requests\Installations\MoveInstallationAgreementRequest;
use App\Http\Resources\Installations\InstallationAgreementResource;
use App\Models\Buildings\Building;
use App\Models\Installations\InstallationAgreement;
use App\Services\Tenancy\TenantContext;

class InstallationAgreementStatusController extends Controller
{
    /** Starts, stops or cancels one of the vendor's own (the permission of that step). */
    public function update(MoveInstallationAgreementRequest $request, string $building, int $agreement, TenantContext $tenant, ManageInstallationAgreements $agreements): InstallationAgreementResource
    {
        $record = Building::allowing('manageBilling', $building);
        $own = InstallationAgreement::query()->collectedBy($record, $tenant->organization()?->id);
        $agreements->moveTo($record, (clone $own)->findOrFail($agreement), $request->string('status')->toString(), $request->reason());

        return new InstallationAgreementResource($own->amounts()->with(['flat', 'author', 'approver', 'installments.line.invoice'])->findOrFail($agreement));
    }
}
