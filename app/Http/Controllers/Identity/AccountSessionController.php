<?php

namespace App\Http\Controllers\Identity;

use App\Actions\Identity\RevokeAccess;
use App\Http\Controllers\Controller;
use App\Http\Resources\Identity\AccessSessionResource;
use App\Models\Identity\AccessSession;
use App\Models\User;
use App\Services\Identity\TrackedAccessSession;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class AccountSessionController extends Controller
{
    /**
     * The user's own open sign-ins, this one first.
     *
     * @return array{data: array<int, mixed>}
     */
    public function index(Request $request): array
    {
        $current = TrackedAccessSession::from($request->session())?->id;

        $sessions = AccessSession::query()
            ->where('user_id', (int) $request->user()?->id)
            ->whereNull('ended_at')
            ->orderByDesc('last_seen_at')
            ->limit(50)
            ->get()
            ->sortByDesc(fn (AccessSession $session): bool => $session->id === $current)
            ->values();

        return ['data' => $sessions->map(fn (AccessSession $session) => (new AccessSessionResource($session, $current))->resolve($request))->all()];
    }

    /**
     * Signs one of the user's other sessions out.
     */
    public function destroy(Request $request, int $session, RevokeAccess $revoke): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $revoke->session($user, $session, TrackedAccessSession::from($request->session())?->id);

        return response()->noContent();
    }
}
