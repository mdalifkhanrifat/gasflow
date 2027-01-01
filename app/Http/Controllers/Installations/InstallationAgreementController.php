<?php

namespace App\Http\Controllers\Installations;

use App\Actions\Installations\ManageInstallationAgreements;
use App\Http\Controllers\Controller;
use App\Http\Requests\Installations\InstallationAgreementTableRequest;
use App\Http\Requests\Installations\SaveInstallationAgreementRequest;
use App\Http\Resources\Installations\InstallationAgreementResource;
use App\Models\Buildings\Building;
use App\Models\Installations\InstallationAgreement;
use App\Services\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * The installation agreements of a building, newest first (billing.view):
 * every vendor's for the building's owner, a vendor's own for itself; one of
 * them with its installments. Drafted by the gas vendor (billing.manage).
 */
class InstallationAgreementController extends Controller
{
    private const array SHOWN = ['flat', 'author', 'approver'];

    public function index(InstallationAgreementTableRequest $request, string $building, TenantContext $tenant): AnonymousResourceCollection
    {
        $record = Building::allowing('viewBilling', $building);

        return InstallationAgreementResource::collection($request->paginate(
            InstallationAgreement::query()->readableIn($record, $tenant->organization()?->id)->amounts()->with(self::SHOWN),
        ))->additional(['meta' => $this->allowed($record)]);
    }

    public function show(string $building, int $agreement, TenantContext $tenant): InstallationAgreementResource
    {
        $record = Building::allowing('viewBilling', $building);
        $found = InstallationAgreement::query()->readableIn($record, $tenant->organization()?->id)->amounts()
            ->with([...self::SHOWN, 'installments' => fn (Relation $parts) => $parts->withOwedDirectly()->with('line.invoice')])->findOrFail($agreement);

        return (new InstallationAgreementResource($found))->additional(['meta' => $this->allowed($record)]);
    }

    public function store(SaveInstallationAgreementRequest $request, ManageInstallationAgreements $agreements): JsonResponse
    {
        $made = $agreements->draft($request->building(), $request->vendor(), $request->terms());

        return (new InstallationAgreementResource($made->load(self::SHOWN)))->response()->setStatusCode(201);
    }

    public function update(SaveInstallationAgreementRequest $request, ManageInstallationAgreements $agreements): InstallationAgreementResource
    {
        $changed = $agreements->change($request->building(), $request->agreement(), $request->terms());

        return new InstallationAgreementResource($changed->load(self::SHOWN));
    }

    /** @return array{manages: bool, decides: bool, receives: bool} */
    private function allowed(Building $building): array
    {
        $manages = Gate::allows('manageBilling', $building);

        return ['manages' => $manages, 'receives' => Gate::allows('recordPayments', $building), 'decides' => $manages && Gate::allows('installation.approve', $building)];
    }
}
