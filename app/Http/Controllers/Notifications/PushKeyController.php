<?php

namespace App\Http\Controllers\Notifications;

use App\Http\Controllers\Controller;
use App\Services\Notifications\PushGateway;
use Illuminate\Http\JsonResponse;

class PushKeyController extends Controller
{
    /**
     * The key a browser subscribes with; null while push is off here.
     */
    public function show(PushGateway $gateway): JsonResponse
    {
        return response()->json(['data' => ['public_key' => $gateway->publicKey()]]);
    }
}
