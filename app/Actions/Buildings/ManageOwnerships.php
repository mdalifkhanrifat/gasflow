<?php

namespace App\Actions\Buildings;

use App\Models\Buildings\Building;
use App\Models\Buildings\BuildingOwnership;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Adds, corrects and ends the owners of a building (ownership.manage; V7.48).
 * The database holds the same rules (owner organization only, at most 100%
 * on a day, no owner under a deleted building); the checks here answer with
 * field errors in the user's language.
 */
final class ManageOwnerships
{
    /**
     * @param  array<string, mixed>  $details  validated by SaveOwnershipRequest
     *
     * @throws ValidationException when the shares would pass 100% on some day
     */
    public function create(Building $building, array $details): BuildingOwnership
    {
        if (isset($details['ownership_share'])) {
            $total = $this->peakShare($building, $details['valid_from'], $details['valid_to'] ?? null, (string) $details['ownership_share']);
            if ($total > 100) {
                throw ValidationException::withMessages(['ownership_share' => __('buildings.shares_over_100', ['total' => $total + 0])]);
            }
        }

        $ownership = new BuildingOwnership;
        $ownership->forceFill([...$details, 'building_id' => $building->id])->save();

        return $ownership->refresh();
    }

    /**
     * @param  array{owner_name: string, contact_phone?: string|null}  $details
     */
    public function correct(BuildingOwnership $ownership, array $details): BuildingOwnership
    {
        $ownership->forceFill($details)->save();

        return $ownership->refresh();
    }

    /**
     * @throws ValidationException when it has an end already
     */
    public function end(BuildingOwnership $ownership, string $lastDay): BuildingOwnership
    {
        if ($ownership->valid_to !== null) {
            throw ValidationException::withMessages(['valid_to' => __('buildings.ownership_ended')]);
        }
        $ownership->forceFill(['valid_to' => $lastDay])->save();

        return $ownership->refresh();
    }

    /**
     * The highest total of shares on a day of the new owner's time, as the
     * database rule lifecycle_guard_total_over_time() counts it.
     */
    private function peakShare(Building $building, string $from, ?string $until, string $share): float
    {
        return (float) DB::scalar(<<<'SQL'
            with others as (
              select valid_from, valid_to, ownership_share from building_ownerships
               where building_id = ? and not is_deleted and ownership_share is not null
                 and valid_from <= coalesce(?::date, 'infinity') and (valid_to is null or valid_to >= ?::date))
            select ?::numeric + coalesce(max((select sum(o.ownership_share) from others o
                                                where o.valid_from <= d and (o.valid_to is null or o.valid_to >= d))), 0)
              from (select ?::date as d union select valid_from from others where valid_from > ?::date) days
            SQL, [$building->id, $until, $from, $share, $from, $from]);
    }
}
