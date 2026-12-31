<?php

namespace App\Actions\Notifications;

use App\Enums\Notifications\PushEvent;
use App\Jobs\Notifications\SendPush;
use App\Models\Buildings\Building;
use App\Models\Metering\MeterReading;
use App\Models\Metering\ReadingApproval;
use App\Models\Metering\ReadingPeriod;
use App\Models\Tenancy\BuildingMembership;
use App\Services\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

/**
 * Tells the people who take readings that there is something to read (owner,
 * 2026-12-31), once the change is committed. Only people of the organization
 * that works: it does not see the members of another one.
 */
final class AnnounceReadings
{
    /** Who is told that readings start. */
    private const string CARETAKER = 'building.caretaker';

    public function __construct(private readonly TenantContext $tenant) {}

    /**
     * To the caretakers of the building, once per period.
     */
    public function started(Building $building, ReadingPeriod $period): void
    {
        $organizationId = $this->tenant->organization()?->id;
        [$first, $last] = $period->readingDays();
        $caretakers = BuildingMembership::query()->active()
            ->join('organization_memberships as members', 'members.id', '=', 'building_memberships.organization_membership_id')
            ->where('building_memberships.building_id', $building->id)
            ->where('members.organization_id', $organizationId)
            ->whereHas('roles', fn (Builder $roles) => $roles->where('roles.code', self::CARETAKER))
            ->pluck('members.user_id')->unique();

        foreach ($caretakers as $userId) {
            $this->tell((int) $userId, $building, PushEvent::ReadingsStarted, "period:{$period->id}", ['first' => $first, 'last' => $last]);
        }
    }

    /**
     * To whoever submitted the reading, each time it is sent back.
     */
    public function returned(Building $building, MeterReading $reading, ReadingApproval $decision): void
    {
        $this->tell($reading->submitted_by, $building, PushEvent::ReadingReturned, "decision:{$decision->id}");
    }

    /**
     * @param  array<string, string>  $days
     */
    private function tell(int $userId, Building $building, PushEvent $event, string $about, array $days = []): void
    {
        $organizationId = $this->tenant->organization()?->id;
        // Nobody is told what they did themselves.
        if ($organizationId === null || $userId === Auth::id()) {
            return;
        }

        // The work is saved by then: a queue that is down must not make it look failed.
        DB::afterCommit(fn () => rescue(fn () => Bus::dispatch(new SendPush($userId, $organizationId, $building->id, $event, $about, $days))));
    }
}
