<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Http\Requests\Reports\MoneyReportRequest;
use App\Http\Resources\Ledger\LedgerEntryResource;
use App\Services\Ledger\Books;
use App\Services\Reports\MoneyReports;
use App\Services\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;

class CashBookController extends Controller
{
    /**
     * The cash book of a month, this one when none is asked for, or that of
     * the bank, the wallet or other money (billing.view in any building).
     */
    public function show(MoneyReportRequest $request, TenantContext $tenant, MoneyReports $reports, Books $books): JsonResponse
    {
        $organization = $tenant->organization() ?? throw new AuthorizationException;
        $buildings = $reports->buildings($organization->id);
        $months = $books->months($organization->id);
        $month = $request->string('month')->toString() ?: ($months[0] ?? now()->format('Y-m'));
        /** @var value-of<MoneyReports::MONEY> $account */
        $account = $request->string('account')->toString() ?: 'cash';
        $book = $reports->cashBook($organization->id, $account, $month, $request->chosen($buildings));

        return response()->json([
            'data' => ['month' => $month, 'account' => $account, ...$book,
                'entries' => array_map(fn (array $entry): array => [...(new LedgerEntryResource($entry['line']))->resolve($request), 'balance' => $entry['balance']], $book['entries'])],
            'meta' => ['organization' => $organization->name, 'months' => $months, 'buildings' => $request->choices($buildings)],
        ]);
    }
}
