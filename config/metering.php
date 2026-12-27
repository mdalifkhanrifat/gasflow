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

];
