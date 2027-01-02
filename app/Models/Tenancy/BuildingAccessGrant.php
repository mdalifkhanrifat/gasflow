<?php

namespace App\Models\Tenancy;

use App\Models\Buildings\Building;
use App\Models\Concerns\HasLifecycle;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Another organization's access to a building (design 01 §4.1): the owner
 * grants it to a grantee with an access role, from a day, until a day or
 * open-ended. Fixed once given (V7.34, D68-2): only its end changes while it
 * runs, and revoked or expired is final; a new grant is a new row. Row-level
 * security shows a grant to its owner and its grantee only; the other side's
 * name comes from access_grant_partner() (D67).
 *
 * @property int $id
 * @property int $building_id
 * @property int $building_owner_organization_id
 * @property int $grantee_organization_id
 * @property string $access_role gas_vendor / building_manager / meter_reader / auditor / read_only
 * @property Carbon $valid_from
 * @property Carbon|null $valid_to
 * @property int|null $granted_by
 * @property Carbon|null $created_at
 * @property string $status pending / active / revoked / expired (status_definitions)
 */
class BuildingAccessGrant extends Model
{
    use HasLifecycle;

    /** The access roles of the grant (the table's CHECK). */
    public const array ACCESS_ROLES = ['gas_vendor', 'building_manager', 'meter_reader', 'auditor', 'read_only'];

    /** @return BelongsTo<Building, $this> */
    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['valid_from' => 'date', 'valid_to' => 'date'];
    }

    /**
     * Marks those whose last day has passed expired, in every organization
     * (an integrity task, V7.83).
     */
    public static function expireEnded(): int
    {
        return (int) DB::scalar('select expire_building_access_grants()');
    }
}
