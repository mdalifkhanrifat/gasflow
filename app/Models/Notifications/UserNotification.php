<?php

namespace App\Models\Notifications;

use App\Models\Concerns\HasLifecycle;
use App\Models\Notifications\Concerns\SentOnce;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A message to a user: one per event, channel and dedupe_key, seen and
 * written only as that user (V7.59).
 *
 * @property int $id
 * @property int $user_id
 * @property int|null $building_id
 * @property string $channel
 * @property string $event_code
 * @property string|null $dedupe_key what it is about
 * @property string|null $subject
 * @property string $message
 * @property string $status queued / sending / sent / delivered / failed / cancelled (status_definitions)
 * @property Carbon|null $sent_at
 * @property string|null $error_message
 */
#[Table('notifications')]
#[Fillable(['user_id', 'building_id', 'channel', 'event_code', 'dedupe_key', 'notification_template_id', 'locale', 'subject', 'message'])]
class UserNotification extends Model
{
    use HasLifecycle, SentOnce;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['sent_at' => 'datetime'];
    }
}
