<?php

namespace App\Http\Resources\Authorization;

use App\Models\Authorization\Role;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A role as the role pickers show it; the interface names it by its code.
 *
 * @mixin Role
 */
class RoleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'code' => $this->code,
            'name' => $this->name,
            'scope' => $this->scope,
            'requires_mfa' => $this->requires_mfa,
        ];
    }
}
