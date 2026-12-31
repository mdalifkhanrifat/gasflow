<?php

namespace App\Services\Reconciliation;

use App\Models\Metering\MeterAssignment;
use App\Models\Metering\ReadingPeriod;
use Illuminate\Support\Facades\DB;

/**
 * What the main meter of a building measured in a period against all its
 * other meters, common area too (owner, 2026-12-27). Without an approved
 * period or exactly one main meter that was read there is a blocker instead
 * of numbers. The numbers are PostgreSQL's, as the database checks them again
 * (reading_period_totals(), V7.60): the approved readings, and what was used
 * before a tenant or meter changed within the period, which is in none. Once
 * a reconciliation is made its own numbers stay.
 */
final readonly class PeriodBalance
{
    /**
     * @param  'period_not_approved'|'no_main_meter'|'several_main_meters'|'main_not_read'|null  $blocker
     * @param  array{id: int, meter_number: string}|null  $mainMeter
     * @param  string|null  $percent  the variance as a share of the main meter; null when that used nothing
     * @param  list<array{meter_number: string, flat: string|null, last_day: string, consumption: string}>  $unreadUse  counted, though in no reading
     */
    private function __construct(
        public ?string $blocker,
        public ?array $mainMeter = null,
        public ?string $mainConsumption = null,
        public ?string $submeterTotal = null,
        public ?string $variance = null,
        public ?string $percent = null,
        public ?bool $withinTolerance = null,
        public array $unreadUse = [],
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
        $made = $period->reconciliation()->first();
        /** @var object{main: string, others: string, variance: string, percent: string|null, within: bool, current: bool} $sums */
        $sums = DB::selectOne(<<<'SQL'
            select main, others, main - others as variance,
                   round(abs(main - others) * 100 / nullif(main, 0), 2) as percent,
                   abs(main - others) * 100 <= main * ?::numeric as within, current
              from (select coalesce(made.main, now.main) as main, coalesce(made.others, now.others) as others,
                           coalesce(made.main = now.main and made.others = now.others, true) as current
                      from reading_period_totals(?, ?) now, (select ?::numeric as main, ?::numeric as others) made) as used
            SQL, [self::tolerance(), $period->id, $main->meter_id, $made?->main_consumption, $made?->submeter_total]);

        return new self(null, self::meter($main), $sums->main, $sums->others, $sums->variance, $sums->percent, $sums->within,
            $sums->current ? self::unreadUse($period) : []);
    }

    /**
     * @return list<array{meter_number: string, flat: string|null, last_day: string, consumption: string}>
     */
    private static function unreadUse(ReadingPeriod $period): array
    {
        $parts = DB::select(<<<'SQL'
            select m.meter_number, f.code as flat, u.last_day, round(u.consumption, 6) as consumption
              from reading_period_unread_use(?) u
              join meters m on m.id = u.meter_id
              join meter_assignments a on a.id = u.meter_assignment_id
              left join flats f on f.id = a.flat_id
             order by u.last_day, m.meter_number
            SQL, [$period->id]);

        /** @var list<array{meter_number: string, flat: string|null, last_day: string, consumption: string}> */
        return array_map(fn (object $part): array => (array) $part, $parts);
    }

    /** @return array{id: int, meter_number: string} */
    private static function meter(MeterAssignment $main): array
    {
        return ['id' => $main->meter_id, 'meter_number' => $main->meter_number];
    }
}
