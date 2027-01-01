<?php

namespace App\Http\Controllers\Payments;

use App\Http\Controllers\Controller;
use App\Models\Buildings\Building;
use App\Services\Payments\CustomerAccount;
use App\Services\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class CustomerAccountController extends Controller
{
    /**
     * What a customer was billed and paid in a building, newest first
     * (billing.view); 404 for one who was never billed there.
     */
    public function show(string $building, int $customer, TenantContext $tenant, CustomerAccount $accounts): JsonResponse
    {
        $record = Building::allowing('viewBilling', $building);
        $account = $accounts->of($record, $customer, $tenant->organization()?->id) ?? abort(404);

        return response()->json(['data' => $account, 'meta' => ['manages' => Gate::allows('recordPayments', $record)]]);
    }
}
