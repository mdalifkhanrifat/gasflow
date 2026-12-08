<?php

namespace App\Http\Requests\Identity;

use App\Http\Requests\TableRequest;
use App\Models\Identity\AccessSession;

/**
 * The open access sessions of the request's organization (membership.view),
 * most recently active first, searched by the user's name and email and the
 * city, filtered by client and device kind.
 */
class ActiveSessionTableRequest extends TableRequest
{
    protected array $sortable = [
        'name' => 'users.name',
        'last_seen_at' => 'access_sessions.last_seen_at',
        'started_at' => 'access_sessions.started_at',
    ];

    protected ?string $defaultSort = '-last_seen_at';

    protected array $filterable = [
        'client_type' => 'access_sessions.client_type',
        'device_kind' => 'access_sessions.device_kind',
    ];

    protected array $searchable = ['users.name', 'users.email', 'access_sessions.ip_city'];

    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', AccessSession::class) ?? false;
    }
}
