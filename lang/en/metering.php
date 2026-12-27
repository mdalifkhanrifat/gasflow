<?php

/*
| Meters, meter types and readings (lang/bn/metering.php).
*/

return [

    'meter_type_retained' => 'The system relies on this meter type, so it stays active.',

    'flat_has_meter' => 'This flat has another meter on or after that day.',
    'flat_unknown' => 'This building has no such flat.',
    'handover_before_placement' => 'The meter has been in this flat since :day; it cannot be handed over before that.',
    'handover_cancelled' => 'This handover was cancelled already.',
    'handover_closing_differs' => 'The meter was taken out that day at :reading; the last reading must be the same.',
    'handover_closing_needed' => 'This handover ended on :day; give its last reading.',
    'handover_day_too_early' => 'The occupant has been billed for this meter since :day; the last day cannot be before that.',
    'handover_ends_later' => 'An occupant is billed for this meter up to :day.',
    'handover_in_use' => 'A reading or an invoice uses this handover, so it cannot be cancelled.',
    'handover_needs_flat' => 'This meter is in no flat, so it cannot be handed over.',
    'handover_not_latest' => 'A later handover follows this one; cancel that first.',
    'handover_not_over' => 'The occupant and the meter are still there, so there is no last reading yet.',
    'handover_occupancy_unknown' => 'This flat has no such owner or tenant.',
    'handover_occupant_left' => 'The occupant billed for this meter leaves on :day; end that occupancy first.',
    'handover_outside_occupancy' => 'The occupant does not live in the flat on that day.',
    'handover_reading_below' => 'The reading is below the last known one (:reading).',
    'handover_reading_differs' => 'The last known reading, of the day before, is :reading; it must be the same.',
    'handover_same_occupancy' => 'This meter is billed to that occupant already.',
    'meter_activate_first' => 'Switch this meter on first.',
    'meter_ended' => 'This meter was removed or replaced; that is final.',
    'meter_has_readings' => 'This meter has readings, so it cannot be deleted; remove it instead.',
    'meter_is_placed' => 'This meter is still in its place (its last day counts); end that first.',
    'meter_measuring_fixed' => 'This no longer changes once the meter was placed or read.',
    'meter_not_placed' => 'This meter is in no place, so nothing can take its place.',
    'meter_placed_then' => 'This meter was placed on or after that day.',
    'meter_type_inactive' => 'The type of this meter is switched off, so no new meter can take it.',
    'period_dates_order' => 'The last day cannot be before the first.',
    'period_first_day_fixed' => 'This period starts on :day, the day after the one before.',
    'period_first_day_future' => 'The next period starts on :day; it can be opened from that day.',
    'period_first_day_needed' => 'Give the first day of the first reading period.',
    'period_has_readings' => 'This period has readings that still count, so it cannot be cancelled; reject them first.',
    'period_missing_reason' => '{1} One meter has no reading; give the reason to approve without it.|[2,*] :count meters have no reading; give the reason to approve without them.',
    'period_move_refused' => 'This reading period cannot move to that status.',
    'period_not_over' => 'This period runs until :day; it can be reviewed from that day.',
    'period_previous_open' => 'The reading period before this one is not approved yet.',
    'period_reason_needed' => 'Give the reason.',
    'period_too_long' => 'A reading period is at most one month: up to :day.',
    'period_undecided' => '{1} One reading still waits for a decision.|[2,*] :count readings still wait for a decision.',
    'placement_day_too_early' => 'The meter has been in its place since :day; its last day cannot be before that.',
    'placement_ended' => 'This placement has ended already.',
    'reading_below_opening' => 'The reading is below the opening reading (:reading).',

];
