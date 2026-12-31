<?php

namespace App\Http\Resources\Identity;

use App\Models\Identity\UserDevice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A device of the signed-in user; the app knows it by its own UUID.
 *
 * @mixin UserDevice
 */
class UserDeviceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->device_uuid,
            'client_type' => $this->client_type,
            'platform' => $this->platform,
            'device_kind' => $this->device_kind,
            'os_name' => $this->os_name,
            'browser_name' => $this->browser_name,
            'device_name' => $this->device_name,
            'app_version' => $this->app_version,
            'locale' => $this->locale,
            'status' => $this->status,
            'push' => $this->push_provider !== null,
            'last_seen_at' => $this->last_seen_at?->toIso8601String(),
        ];
    }
}
