<?php

namespace App\Http\Resources\Portal;

use App\Models\Portal\GuestLink;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The link of a bill as its vendor sees it, without its address.
 *
 * @mixin GuestLink
 */
class GuestLinkResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $author = $this->author;

        return [
            'expires_at' => $this->expires_at->toIso8601String(),
            'opened_days' => $this->use_count,
            'opened_at' => $this->last_used_at?->toIso8601String(),
            'created_by' => $author === null ? null : ['id' => $author->public_id, 'name' => $author->name],
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
