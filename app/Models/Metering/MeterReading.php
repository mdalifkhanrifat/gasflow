<?php

namespace App\Models\Metering;

use App\Models\Attachments\Attachment;
use App\Models\Concerns\HasLifecycle;
use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * What a meter showed for a reading period (V7.56). The server works out
 * everything but the reading and its time (SubmitReadings). Once approved its
 * numbers stay: a wrong one is superseded and read again. Reached only
 * through its period: who reads and writes it is BuildingPolicy.
 *
 * @property int $id
 * @property int $building_id
 * @property int $reading_period_id
 * @property int $meter_id
 * @property int|null $meter_assignment_id the placement on the day it was read
 * @property int|null $meter_occupancy_assignment_id the handover on that day: whom it is billed to
 * @property string $previous_reading
 * @property string $current_reading
 * @property string $meter_factor_snapshot
 * @property string $consumption
 * @property Carbon $reading_taken_at
 * @property int $submitted_by who submitted it last
 * @property Carbon $submitted_at
 * @property string $idempotency_key
 * @property string|null $notes
 * @property int|null $evidence_attachment_id its photo, which stays once it is decided (V7.57)
 * @property-read MeterReading|null $replaces the superseded reading it corrects, after loadDetail()
 * @property string $status submitted / correction_requested / approved / rejected / superseded (status_definitions)
 */
class MeterReading extends Model
{
    use HasLifecycle;

    /** Statuses in which it no longer counts, so its meter can be read again. */
    public const array DROPPED = ['rejected', 'superseded'];

    /** Statuses in which its photo can be added or replaced. */
    public const array UNDECIDED = ['submitted', 'correction_requested'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'previous_reading' => 'decimal:6', 'current_reading' => 'decimal:6', 'consumption' => 'decimal:6',
            'meter_factor_snapshot' => 'decimal:6', 'reading_taken_at' => 'datetime', 'submitted_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Meter, $this> */
    public function meter(): BelongsTo
    {
        return $this->belongsTo(Meter::class);
    }

    /** @return BelongsTo<MeterAssignment, $this> */
    public function placement(): BelongsTo
    {
        return $this->belongsTo(MeterAssignment::class, 'meter_assignment_id');
    }

    /** @return BelongsTo<User, $this> */
    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    /** @return BelongsTo<Attachment, $this> */
    public function photo(): BelongsTo
    {
        return $this->belongsTo(Attachment::class, 'evidence_attachment_id');
    }

    /** @return HasMany<ReadingApproval, $this> */
    public function approvals(): HasMany
    {
        return $this->hasMany(ReadingApproval::class);
    }

    /** @return HasMany<MeterReadingRevision, $this> */
    public function revisions(): HasMany
    {
        return $this->hasMany(MeterReadingRevision::class);
    }

    /**
     * Those that count: neither rejected, superseded nor deleted.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function standing(Builder $query): void
    {
        $query->where($query->qualifyColumn('is_deleted'), false)->whereNotIn($query->qualifyColumn('status'), self::DROPPED);
    }

    /**
     * The reading this one was made to correct: SubmitReadings supersedes it
     * and makes this one right after, so it is the one before of its meter.
     */
    private function corrected(): ?self
    {
        $before = self::query()->live()->where('reading_period_id', $this->reading_period_id)->where('meter_id', $this->meter_id)
            ->where('id', '<', $this->id)->orderByDesc('id')->first();

        return $before?->status === 'superseded' ? $before : null;
    }

    /**
     * With all that MeterReadingResource shows.
     */
    public function loadDetail(): static
    {
        $this->setRelation('replaces', $this->corrected()?->load(['revisions' => fn ($revisions) => $revisions->with('submitter')->orderBy('revision_no')]));

        return $this->load(['meter', 'placement.flat', 'submitter', 'photo',
            'approvals' => fn ($approvals) => $approvals->with('reviewer')->orderBy('id'),
            'revisions' => fn ($revisions) => $revisions->with('submitter')->orderBy('revision_no')]);
    }
}
