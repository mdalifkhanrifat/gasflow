<?php

namespace App\Http\Controllers\Identity;

use App\Actions\Identity\RegisterDevice;
use App\Http\Controllers\Controller;
use App\Http\Requests\Identity\RegisterDeviceRequest;
use App\Http\Resources\Identity\UserDeviceResource;
use App\Models\User;
use App\Services\RequestContext\Device;
use Illuminate\Http\JsonResponse;

class UserDeviceController extends Controller
{
    /**
     * Register this device of the signed-in user, or refresh it (PUT: the app
     * picks the UUID, so a repeat is harmless).
     */
    public function update(RegisterDeviceRequest $request, string $deviceUuid, RegisterDevice $register): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $device = $request->attributes->get(Device::REQUEST_ATTRIBUTE);
        /** @var array{client_type: string, platform: string, device_name?: string|null, app_version?: string|null, locale?: string|null} $details */
        $details = $request->validated();

        $userDevice = $register->handle(
            $user,
            $deviceUuid,
            $details,
            $device instanceof Device ? $device : null,
            $request->ip(),
        );

        return new UserDeviceResource($userDevice)
            ->response()
            ->setStatusCode($userDevice->wasRecentlyCreated ? 201 : 200);
    }
}
