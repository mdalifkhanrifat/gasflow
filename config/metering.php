<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Days a meter may be read for a period (owner, 2026-12-27)
    |--------------------------------------------------------------------------
    |
    | A reading belongs to a period when it was taken from this many days
    | before the last day of the period to this many days after it, in the
    | building's timezone. A meter read on no such day stays missing, and what
    | it used counts in the next period. Read only through
    | App\Models\Metering\ReadingPeriod::readingDays().
    |
    */

    'reading_days_before' => (int) env('READING_DAYS_BEFORE', 5),
    'reading_days_after' => (int) env('READING_DAYS_AFTER', 7),

    /*
    |--------------------------------------------------------------------------
    | Variance a reconciliation may be accepted with (owner, 2026-12-27)
    |--------------------------------------------------------------------------
    |
    | Percent of the main meter by which all other meters together may differ
    | from it, either way. Above it the reconciliation is adjusted with a note.
    | Read only through App\Services\Reconciliation\PeriodBalance.
    |
    */

    'reconciliation_tolerance_percent' => (float) env('RECONCILIATION_TOLERANCE_PERCENT', 5),

];
