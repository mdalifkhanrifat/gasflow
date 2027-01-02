<?php

namespace App\Http\Controllers\Portal;

use App\Actions\Portal\FindCustomerBills;
use App\Http\Controllers\Controller;
use App\Http\Requests\Portal\FindBillsRequest;
use App\Http\Resources\Portal\CustomerBillsResource;
use Illuminate\Http\JsonResponse;

/**
 * A customer's own bills, payments and rates, by meter and mobile number.
 * Asked with POST, as addresses are written to logs.
 */
class CustomerBillsController extends Controller
{
    public function store(FindBillsRequest $request, FindCustomerBills $find): JsonResponse
    {
        $bills = $find->handle($request->string('meter_number')->toString(), $request->string('phone')->toString(),
            fn (array $account): array => (new CustomerBillsResource($account))->resolve($request));

        return response()->json(['data' => $bills])->header('Cache-Control', 'no-store, private');
    }
}
