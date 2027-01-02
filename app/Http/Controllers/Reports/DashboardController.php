<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\Subscriptions\BuildingSubscription;
use App\Services\Licensing\LicenseState;
use App\Services\Reports\DashboardOverview;
use App\Services\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class DashboardController extends Controller
{
    /**
     * The first page after signing in: the request's organization as far as
     * the user reads it, or without one the platform for its own staff.
     */
    public function show(Request $request, TenantContext $tenant, DashboardOverview $overview, LicenseState $license): JsonResponse
    {
        $organization = $tenant->organization();

        return response()->json(['data' => [
            'places' => $organization === null ? null : $overview->places($organization->id),
            'money' => $organization === null ? null : $overview->money($organization->id),
            'attention' => $organization === null ? null : $overview->attention($organization->id),
            'platform' => $organization === null && Gate::allows('viewPlatform', BuildingSubscription::class)
                ? [...$overview->platform((int) $request->user()?->id), 'license_ends' => $license->endsSoon()] : null,
        ]]);
    }
}
