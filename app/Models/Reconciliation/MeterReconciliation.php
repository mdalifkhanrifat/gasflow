<?php

namespace App\Models\Reconciliation;

use App\Models\Concerns\HasLifecycle;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The main meter of a building against its other meters in one approved
 * reading period (V7.58), decided once. The database checks its totals
 * against the readings and fills in who decided, and when. A period has one
 * that is not rejected. Written by ReconcileMeters.
 *
 * @property int $id
 * @property int $building_id
 * @property int $reading_period_id
 * @property int $main_meter_id
 * @property string $main_consumption
 * @property string $submeter_total
 * @property string $variance
 * @property string|null $resolution_note why it was adjusted or rejected
 * @property string $status pending_review / accepted / adjusted / rejected (status_definitions)
 * @property int|null $reviewed_by
 * @property Carbon|null $reviewed_at
 * @property Carbon $created_at
 */
class MeterReconciliation extends Model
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
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
