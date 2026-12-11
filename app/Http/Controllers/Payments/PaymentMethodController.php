<?php

namespace App\Http\Controllers\Payments;

use App\Http\Controllers\Controller;
use App\Http\Resources\Payments\PaymentMethodResource;
use App\Models\Payments\PaymentMethod;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class PaymentMethodController extends Controller
{
    /**
     * The payment methods a new payment may use, for any signed-in user (a
     * platform catalogue without tenant data).
     */
    public function index(): AnonymousResourceCollection
    {
        return PaymentMethodResource::collection(PaymentMethod::usable()->get());
    }
}
