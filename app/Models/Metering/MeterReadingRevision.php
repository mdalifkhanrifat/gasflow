<?php

namespace App\Models\Metering;

use App\Models\Concerns\HasLifecycle;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Why an approved reading was superseded, and the numbers that took its place
 * (V7.56); written once by SubmitReadings::correct().
 *
 * @property int $id
 * @property int $meter_reading_id the superseded reading
 * @property int $revision_no
 * @property string $previous_reading
 * @property string $current_reading
 * @property string $consumption
 * @property string $reason
 * @property int $submitted_by
 * @property Carbon $created_at
 */
class MeterReadingRevision extends Model
{
    use HasLifecycle;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['previous_reading' => 'decimal:6', 'current_reading' => 'decimal:6', 'consumption' => 'decimal:6'];
    }

    /** @return BelongsTo<User, $this> */
    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }
}
