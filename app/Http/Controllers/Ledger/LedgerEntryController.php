<?php

namespace App\Http\Controllers\Ledger;

use App\Http\Controllers\Controller;
use App\Http\Requests\Ledger\LedgerEntryTableRequest;
use App\Http\Resources\Ledger\LedgerEntryResource;
use App\Models\Ledger\PostedLine;
use App\Services\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class LedgerEntryController extends Controller
{
    /** The entries of a ready-made account of the organization in a month (ledger.close). */
    public function index(LedgerEntryTableRequest $request, string $account, TenantContext $tenant): AnonymousResourceCollection
    {
        $organization = $tenant->organization() ?? throw new AuthorizationException;

        return LedgerEntryResource::collection($request->paginate(
            PostedLine::query()->inAccount($organization->id, $account, $request->string('month')->toString())->sources(),
        ));
    }
}
