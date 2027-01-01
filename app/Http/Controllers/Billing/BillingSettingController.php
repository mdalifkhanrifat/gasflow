<?php

namespace App\Http\Controllers\Billing;

use App\Actions\Billing\ManageBillingSettings;
use App\Http\Controllers\Controller;
use App\Http\Requests\Billing\StoreBillingSettingRequest;
use App\Http\Resources\Billing\BillingSettingResource;
use App\Models\Billing\BillingSetting;
use App\Models\Buildings\Building;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * How often a building's gas vendor bills it (V7.22), newest first: each
 * from its day until the next. Read with tariff.view, decided with
 * tariff.approve (meta.decides).
 */
class BillingSettingController extends Controller
{
    public function index(string $building): AnonymousResourceCollection
    {
        $record = Building::allowing('viewTariffs', $building);

        return BillingSettingResource::collection(
            $record->billingSettings()->where('billing_mode', BillingSetting::VENDOR_BILLING)->orderByDesc('effective_from')->get(),
        )->additional(['meta' => ['decides' => Gate::allows('decideTariffs', $record)]]);
    }

    public function store(StoreBillingSettingRequest $request, ManageBillingSettings $settings): JsonResponse
    {
        return (new BillingSettingResource($settings->add($request->building(), $request->details())))->response()->setStatusCode(201);
    }

    public function destroy(string $building, int $setting, ManageBillingSettings $settings): Response
    {
        $record = Building::allowing('decideTariffs', $building);
        $settings->remove($record, $record->billingSettings()->where('billing_mode', BillingSetting::VENDOR_BILLING)->findOrFail($setting));

        return response()->noContent();
    }
}
