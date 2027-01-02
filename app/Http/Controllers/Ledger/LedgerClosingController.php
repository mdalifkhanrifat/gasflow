<?php

namespace App\Http\Controllers\Ledger;

use App\Actions\Ledger\CloseMonth;
use App\Http\Controllers\Controller;
use App\Http\Requests\Ledger\CloseMonthRequest;
use App\Services\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;

class LedgerClosingController extends Controller
{
    public function store(CloseMonthRequest $request, TenantContext $tenant, CloseMonth $close): JsonResponse
    {
        $month = $request->string('month')->toString();
        $close->handle($tenant->organization() ?? throw new AuthorizationException, $month);

        return response()->json(['data' => ['month' => $month]], 201);
    }
}
