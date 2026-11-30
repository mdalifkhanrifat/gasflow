<?php

namespace App\Http\Resources\Identity;

use App\Models\Identity\AccessSession;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One of the user's own sign-ins, for the Profile page: where and how, and
 * whether it is this one.
 *
 * @mixin AccessSession
 */
class AccessSessionResource extends JsonResource
{
    public function __construct(AccessSession $session, private readonly ?int $currentId = null)
    {
        parent::__construct($session);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'client_type' => $this->client_type,
            'device_kind' => $this->device_kind,
            'os_name' => $this->os_name,
            'browser_name' => $this->browser_name,
            'ip_city' => $this->ip_city,
            'ip_country' => $this->ip_country,
            'login_method' => $this->login_method,
            'mfa_method' => $this->mfa_method,
            'started_at' => $this->started_at->toIso8601String(),
            'last_seen_at' => $this->last_seen_at->toIso8601String(),
            'current' => $this->id === $this->currentId,
        ];
    }
}
