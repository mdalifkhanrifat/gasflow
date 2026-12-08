<?php

namespace App\Models\Organizations;

use App\Models\Concerns\IsReadOnly;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One organization in the platform's organization directory (D73-4, design
 * V7.39), read from the integrity lookup platform_organization_directory():
 * every organization that is not deleted, with its working members and the
 * buildings it owns, for a holder of platform.organization_directory and
 * nobody else (the lookup answers anyone else with no rows).
 *
 * @property string $public_id
 * @property string $code
 * @property string $name
 * @property string $organization_type
 * @property string $status
 * @property Carbon $created_at
 * @property int $member_count
 * @property int $building_count
 */
final class OrganizationDirectoryEntry extends Model
{
    use IsReadOnly;

    protected $table = 'organization_directory';

    protected $primaryKey = 'public_id';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    /**
     * The directory as a query that can be searched, filtered, sorted and paginated.
     *
     * @return Builder<self>
     */
    public static function listing(): Builder
    {
        return self::query()->fromRaw('platform_organization_directory() as organization_directory');
    }

    /**
     * The figures of the whole directory: organizations by status, and their
     * working members and owned buildings in all.
     *
     * @return array{organizations: int, statuses: array<string, int>, members: int, buildings: int}
     */
    public static function summary(): array
    {
        $byStatus = self::listing()
            ->toBase()
            ->selectRaw('status, count(*) as organizations, sum(member_count) as members, sum(building_count) as buildings')
            ->groupBy('status')
            ->orderBy('status')
            ->get();

        return [
            'organizations' => (int) $byStatus->sum('organizations'),
            'statuses' => $byStatus->mapWithKeys(fn (object $row): array => [(string) $row->status => (int) $row->organizations])->all(),
            'members' => (int) $byStatus->sum('members'),
            'buildings' => (int) $byStatus->sum('buildings'),
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
            'member_count' => 'integer',
            'building_count' => 'integer',
        ];
    }
}
