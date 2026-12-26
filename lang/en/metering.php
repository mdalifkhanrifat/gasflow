<?php

/*
| Meters, meter types and readings (lang/bn/metering.php).
*/

return [

    'meter_type_retained' => 'The system relies on this meter type, so it stays active.',

    'flat_has_meter' => 'This flat has another meter on or after that day.',
    'flat_unknown' => 'This building has no such flat.',
    'meter_activate_first' => 'Switch this meter on first.',
    'meter_ended' => 'This meter was removed or replaced; that is final.',
    'meter_has_readings' => 'This meter has readings, so it cannot be deleted; remove it instead.',
    'meter_is_placed' => 'This meter is still in its place (its last day counts); end that first.',
    'meter_measuring_fixed' => 'This no longer changes once the meter was placed or read.',
    'meter_not_placed' => 'This meter is in no place, so nothing can take its place.',
    'meter_placed_then' => 'This meter was placed on or after that day.',
    'meter_type_inactive' => 'The type of this meter is switched off, so no new meter can take it.',
    'placement_day_too_early' => 'The meter has been in its place since :day; its last day cannot be before that.',
    'placement_ended' => 'This placement has ended already.',
    'reading_below_opening' => 'The reading is below the opening reading (:reading).',

];
