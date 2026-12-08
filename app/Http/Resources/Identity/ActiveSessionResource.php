<?php

namespace App\Http\Resources\Identity;

use App\Models\Identity\AccessSession;
use App\Models\User;
use App\Services\Identity\TrackedAccessSession;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Date;

/**
 * An open sign-in to the organization for the Active users page: who, from
 * which device and place, since when, whether online now (seen within
 * AccessSession::ONLINE_MINUTES) and whether it is the viewer's own.
 *
 * @mixin AccessSession
 */
class ActiveSessionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $user = $this->user;

        return [
            'id' => $this->id,
            'user' => $user instanceof User
                ? ['id' => $user->public_id, 'name' => $user->name, 'email' => $user->email]
                : null,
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
            'online' => $this->last_seen_at->greaterThanOrEqualTo(Date::now()->subMinutes(AccessSession::ONLINE_MINUTES)),
            'current' => $request->hasSession() && $this->id === TrackedAccessSession::from($request->session())?->id,
        ];
    }
}
