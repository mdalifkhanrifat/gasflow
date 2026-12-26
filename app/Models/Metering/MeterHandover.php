<?php

namespace App\Models\Metering;

use App\Models\Buildings\FlatOccupancy;
use App\Models\Concerns\HasLifecycle;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Whom a placed meter is billed to for a time (V7.55): one owner or tenant
 * occupancy a day, inside the days of both. First day and opening reading
 * never change; the last day and closing reading are written once. Active,
 * or cancelled for good while nothing uses it. Reached only through its meter.
 *
 * @property int $id
 * @property int $meter_assignment_id
 * @property int $flat_occupancy_id
 * @property int $flat_id
 * @property bool $is_billing_responsible
 * @property Carbon $valid_from
 * @property Carbon|null $valid_to the last day; null: still billed
 * @property string $opening_reading
 * @property string|null $closing_reading
 * @property string|null $handover_note
 * @property string $status active / cancelled (status_definitions)
 */
class MeterHandover extends Model
{
    use HasLifecycle;

    /** Occupancies a meter can be billed to (FlatOccupancy::TYPES). */
    public const array BILLED_TYPES = ['owner', 'tenant'];

    protected $table = 'meter_occupancy_assignments';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'is_billing_responsible' => 'boolean', 'valid_from' => 'date', 'valid_to' => 'date',
            'opening_reading' => 'decimal:6', 'closing_reading' => 'decimal:6',
        ];
    }

    /** @return BelongsTo<MeterAssignment, $this> */
    public function placement(): BelongsTo
    {
        return $this->belongsTo(MeterAssignment::class, 'meter_assignment_id');
    }

    /** @return BelongsTo<FlatOccupancy, $this> */
    public function occupancy(): BelongsTo
    {
        return $this->belongsTo(FlatOccupancy::class, 'flat_occupancy_id');
    }

    /**
     * Whether a reading or an invoice that still counts was made on it.
     */
    public function isInUse(): bool
    {
        return DB::table('meter_readings')->where('meter_occupancy_assignment_id', $this->id)->whereNotIn('status', ['rejected', 'superseded'])->exists()
            || DB::table('invoices')->where('meter_occupancy_assignment_id', $this->id)->where('status', '<>', 'void')->exists();
    }

    /**
     * With its occupancy and that customer, as far as the reader sees them.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function withOccupant(Builder $query): void
    {
        $query->with(['occupancy' => fn ($occupancy) => $occupancy->withCustomer()]);
    }

    /**
     * Those that count: neither cancelled nor deleted.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function standing(Builder $query): void
    {
        $query->where($query->qualifyColumn('is_deleted'), false)->where($query->qualifyColumn('status'), 'active');
    }
}
