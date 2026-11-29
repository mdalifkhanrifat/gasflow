<?php

namespace App\Models\Audit;

use App\Models\Concerns\HasLifecycle;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One entry of the business audit trail (design 02 §14): who did what to which
 * record, within an organization. Append-only: the runtime roles cannot
 * change or delete it, and its actor is always the user of the request that
 * wrote it (V7.29).
 *
 * @property int $id
 * @property int|null $organization_id
 * @property int|null $building_id
 * @property int|null $actor_user_id
 * @property string $action
 * @property string $subject_type
 * @property int $subject_id
 * @property string|null $reason
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property Carbon $created_at
 */
#[Fillable([
    'organization_id', 'building_id', 'action', 'subject_type', 'subject_id',
    'old_values', 'new_values', 'reason', 'ip_address', 'user_agent',
])]
class AuditLog extends Model
{
    use HasLifecycle;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['old_values' => 'array', 'new_values' => 'array'];
    }
}
