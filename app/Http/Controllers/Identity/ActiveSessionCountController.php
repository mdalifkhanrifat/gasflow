<?php

namespace App\Http\Controllers\Identity;

use App\Http\Controllers\Controller;
use App\Models\Identity\AccessSession;
use App\Services\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Gate;

class ActiveSessionCountController extends Controller
{
    /**
     * The figures above the Active users list: open sessions of the request's
     * organization, and the users online now (seen within
     * AccessSession::ONLINE_MINUTES) in all and by device kind.
     *
     * @return array{data: array{open_sessions: int, online_sessions: int, online_users: int, online_minutes: int, devices: array<string, int>}}
     */
    public function index(TenantContext $tenant): array
    {
        $organization = $tenant->organization() ?? throw new AuthorizationException;
        Gate::authorize('viewAny', AccessSession::class);

        $open = AccessSession::query()
            ->where('organization_id', $organization->id)
            ->whereNull('ended_at');
        $online = (clone $open)->where('last_seen_at', '>=', Date::now()->subMinutes(AccessSession::ONLINE_MINUTES));

        /** @var array<string, int> $devices */
        $devices = (clone $online)
            ->groupBy('device_kind')
            ->orderBy('device_kind')
            ->selectRaw('device_kind, count(distinct user_id) as users')
            ->pluck('users', 'device_kind')
            ->map(fn (mixed $users): int => (int) $users)
            ->all();

        return ['data' => [
            'open_sessions' => (clone $open)->count(),
            'online_sessions' => (clone $online)->count(),
            'online_users' => (int) (clone $online)->distinct()->count('user_id'),
            'online_minutes' => AccessSession::ONLINE_MINUTES,
            'devices' => $devices,
        ]];
    }
}
