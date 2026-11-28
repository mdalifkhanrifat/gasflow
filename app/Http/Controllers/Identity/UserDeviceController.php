<?php

namespace App\Http\Controllers\Identity;

use App\Actions\Identity\RegisterDevice;
use App\Http\Controllers\Controller;
use App\Http\Requests\Identity\RegisterDeviceRequest;
use App\Http\Resources\Identity\UserDeviceResource;
use App\Models\User;
use App\Services\Identity\TrackedAccessSession;
use App\Services\RequestContext\Device;
use Illuminate\Http\JsonResponse;

class UserDeviceController extends Controller
{
    /**
     * Register this device of the signed-in user, or refresh it (PUT: the app
     * picks the UUID, so a repeat is harmless). The current sign-in, if not
     * tied to a device yet, belongs to this one from now on.
     */
    public function update(RegisterDeviceRequest $request, string $deviceUuid, RegisterDevice $register): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $device = $request->attributes->get(Device::REQUEST_ATTRIBUTE);
        $tracked = TrackedAccessSession::from($request->session());
        /** @var array{client_type: string, platform: string, device_name?: string|null, app_version?: string|null, locale?: string|null} $details */
        $details = $request->validated();

        $userDevice = $register->handle(
            $user,
            $deviceUuid,
            $details,
            $device instanceof Device ? $device : null,
            $request->ip(),
            $tracked?->id,
        );

        // The rest of this sign-in runs on the device it was just tied to.
        if ($tracked !== null && $tracked->deviceId === null) {
            $tracked->onDevice($userDevice->id)->keepIn($request->session());
        }

        return new UserDeviceResource($userDevice)
            ->response()
            ->setStatusCode($userDevice->wasRecentlyCreated ? 201 : 200);
    }
}
