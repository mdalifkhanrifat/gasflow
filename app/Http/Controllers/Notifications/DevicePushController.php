<?php

namespace App\Http\Controllers\Notifications;

use App\Actions\Notifications\SubscribeDevice;
use App\Http\Controllers\Controller;
use App\Http\Requests\Notifications\SubscribeDeviceRequest;
use App\Http\Resources\Identity\UserDeviceResource;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class DevicePushController extends Controller
{
    /**
     * Send this device of the signed-in user push messages (PUT: a browser
     * that renews its subscription says so again).
     */
    public function update(SubscribeDeviceRequest $request, string $deviceUuid, SubscribeDevice $subscribe): UserDeviceResource
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return new UserDeviceResource($subscribe->on($user, $deviceUuid, $request->subscription()));
    }

    public function destroy(Request $request, string $deviceUuid, SubscribeDevice $subscribe): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $subscribe->off($user, $deviceUuid);

        return response()->noContent();
    }
}
