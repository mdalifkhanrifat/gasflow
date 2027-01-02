<?php

namespace App\Http\Controllers\Ledger;

use App\Http\Controllers\Controller;
use App\Http\Requests\Ledger\TrialBalanceRequest;
use App\Services\Ledger\Books;
use App\Services\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;

class TrialBalanceController extends Controller
{
    /**
     * What every account of the organization held in a month, this one when
     * none is asked for, and the month to close next (ledger.close).
     */
    public function show(TrialBalanceRequest $request, TenantContext $tenant, Books $books): JsonResponse
    {
        $organization = $tenant->organization() ?? throw new AuthorizationException;
        $months = $books->months($organization->id);
        $month = $request->string('month')->toString() ?: ($months[0] ?? now()->format('Y-m'));

        return response()->json([
            'data' => ['month' => $month, 'closed' => $month <= ($books->closedUntil($organization->id) ?? ''), 'accounts' => $books->accounts($organization->id, $month)],
            'meta' => ['organization' => $organization->name, 'months' => $months, 'closable' => $books->closable($organization->id), 'gaps' => $books->gaps($organization->id)],
        ]);
    }
}
