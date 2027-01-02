<?php

namespace App\Http\Controllers\Notifications;

use App\Http\Controllers\Controller;
use App\Http\Requests\Notifications\CustomerMessageTableRequest;
use App\Http\Resources\Notifications\CustomerMessageResource;
use App\Models\Buildings\Building;
use App\Models\Notifications\CustomerMessage;
use App\Services\Tenancy\TenantContext;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * What the organization told the customers of a building about its bills and
 * payments, newest first (billing.view); another vendor's are not shown.
 */
class CustomerMessageController extends Controller
{
    public function index(CustomerMessageTableRequest $request, string $building, TenantContext $tenant): AnonymousResourceCollection
    {
        $record = Building::allowing('viewBilling', $building);

        return CustomerMessageResource::collection($request->paginate(
            CustomerMessage::query()->sentIn($record, $tenant->organization()?->id)->with(['invoice', 'payment' => fn ($payment) => $payment->names()]),
        ));
    }
}
