<?php

namespace App\Models\Metering;

use App\Models\Concerns\HasLifecycle;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One decision on a reading (V7.56), written once by ReviewReadings; the
 * database fills in who decided.
 *
 * @property int $id
 * @property int $meter_reading_id
 * @property int $reviewer_user_id
 * @property string $decision approved / rejected / correction_requested
 * @property string|null $reason
 * @property Carbon $reviewed_at
 */
class ReadingApproval extends Model
{
    use HasLifecycle;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['reviewed_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_user_id');
    }
}
