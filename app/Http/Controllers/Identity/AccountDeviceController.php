<?php

namespace App\Http\Controllers\Identity;

use App\Actions\Identity\RevokeAccess;
use App\Http\Controllers\Controller;
use App\Http\Resources\Identity\UserDeviceResource;
use App\Models\Identity\UserDevice;
use App\Models\User;
use App\Services\Identity\TrackedAccessSession;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class AccountDeviceController extends Controller
{
    /**
     * The user's own registered devices that are not revoked.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        return UserDeviceResource::collection(UserDevice::query()
            ->where('user_id', (int) $request->user()?->id)
            ->where('status', '!=', 'revoked')
            ->orderByDesc('last_seen_at')
            ->get());
    }

    /**
     * Revokes one of the user's other devices and signs its sessions out.
     */
    public function destroy(Request $request, string $deviceUuid, RevokeAccess $revoke): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $revoke->device($user, $deviceUuid, TrackedAccessSession::from($request->session())?->deviceId);

        return response()->noContent();
    }
}
