<?php

namespace App\Services\Reconciliation;

use App\Models\Metering\MeterAssignment;
use App\Models\Metering\ReadingPeriod;
use Illuminate\Support\Facades\DB;

/**
 * What the main meter of a building measured in a period against all its
 * other meters, common area too (owner, 2026-12-27). Without an approved
 * period or exactly one main meter that was read there is a blocker instead
 * of numbers. The numbers are PostgreSQL's, as the database checks them again.
 */
final readonly class PeriodBalance
{
    /**
     * @param  'period_not_approved'|'no_main_meter'|'several_main_meters'|'main_not_read'|null  $blocker
     * @param  array{id: int, meter_number: string}|null  $mainMeter
     * @param  string|null  $percent  the variance as a share of the main meter; null when that used nothing
     */
    private function __construct(
        public ?string $blocker,
        public ?array $mainMeter = null,
        public ?string $mainConsumption = null,
        public ?string $submeterTotal = null,
        public ?string $variance = null,
        public ?string $percent = null,
        public ?bool $withinTolerance = null,
    ) {}

    public static function of(ReadingPeriod $period): self
    {
        if (! in_array($period->status, ReadingPeriod::SETTLED, true)) {
            return new self('period_not_approved');
        }

        $mains = $period->placements()->where('meter_assignments.meter_type', 'main')->get();
        $main = $mains->first();
        if ($main === null || $mains->count() > 1) {
            return new self($main === null ? 'no_main_meter' : 'several_main_meters');
        }
        if ($main->reading_state !== 'approved') {
            return new self('main_not_read', self::meter($main));
        }

        return self::measure($period, $main);
    }

    /**
     * How far, in percent of the main meter, the others may differ from it.
     */
    public static function tolerance(): float
    {
        return config()->float('metering.reconciliation_tolerance_percent');
    }

    private static function measure(ReadingPeriod $period, MeterAssignment $main): self
    {
        /** @var object{main: string, others: string, variance: string, percent: string|null, within: bool} $sums */
        $sums = DB::selectOne(<<<'SQL'
            select main, others, main - others as variance,
                   round(abs(main - others) * 100 / nullif(main, 0), 2) as percent,
                   abs(main - others) * 100 <= main * ?::numeric as within
              from (select coalesce(sum(r.consumption) filter (where r.meter_id = ?), 0) as main,
                           coalesce(sum(r.consumption) filter (where m.meter_type <> 'main'), 0) as others
                      from meter_readings r join meters m on m.id = r.meter_id
                     where r.reading_period_id = ? and r.status = 'approved' and not r.is_deleted) as used
            SQL, [self::tolerance(), $main->meter_id, $period->id]);

        return new self(null, self::meter($main), $sums->main, $sums->others, $sums->variance, $sums->percent, $sums->within);
    }

    /** @return array{id: int, meter_number: string} */
    private static function meter(MeterAssignment $main): array
    {
        return ['id' => $main->meter_id, 'meter_number' => $main->meter_number];
    }
}
