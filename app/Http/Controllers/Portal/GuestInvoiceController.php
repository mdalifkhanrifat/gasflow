<?php

namespace App\Http\Controllers\Portal;

use App\Actions\Portal\OpenGuestLink;
use App\Http\Controllers\Controller;
use App\Http\Resources\Portal\GuestInvoiceResource;
use App\Models\Billing\Invoice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The bill of a link, for whoever has it. The token comes in a header, as
 * addresses are written to logs.
 */
class GuestInvoiceController extends Controller
{
    public const string TOKEN_HEADER = 'X-Guest-Link';

    public function show(Request $request, OpenGuestLink $open): JsonResponse
    {
        $response = $open->handle((string) $request->header(self::TOKEN_HEADER),
            fn (Invoice $invoice): JsonResponse => (new GuestInvoiceResource($invoice))->response());
        abort_if($response === null, 404);

        return $response->header('Cache-Control', 'no-store, private');
    }
}
