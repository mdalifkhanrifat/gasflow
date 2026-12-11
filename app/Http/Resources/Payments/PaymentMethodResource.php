<?php

namespace App\Http\Resources\Payments;

use App\Models\Payments\PaymentMethod;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A payment method with its name in every language.
 *
 * @mixin PaymentMethod
 */
class PaymentMethodResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'code' => $this->code,
            'name' => $this->translated('name'),
            'type' => $this->method_type,
        ];
    }
}
