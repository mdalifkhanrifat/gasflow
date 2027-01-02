<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Http\Requests\Reports\MoneyReportRequest;
use App\Services\Reports\MoneyReports;
use App\Services\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;

class ArrearsController extends Controller
{
    /** What each customer owes the organization today, by age (billing.view in any building). */
    public function show(MoneyReportRequest $request, TenantContext $tenant, MoneyReports $reports): JsonResponse
    {
        $organization = $tenant->organization() ?? throw new AuthorizationException;
        $buildings = $reports->buildings($organization->id);

        return response()->json([
            'data' => $reports->arrears($organization->id, $request->chosen($buildings)),
            'meta' => ['organization' => $organization->name, 'buildings' => $request->choices($buildings)],
        ]);
    }
}
