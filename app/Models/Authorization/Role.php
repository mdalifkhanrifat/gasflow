<?php

namespace App\Models\Authorization;

use App\Models\Concerns\HasLifecycle;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A role of the RBAC catalogue (design 01 §12.2): platform, organization or
 * building scope, holding permissions through role_permissions. The runtime
 * only reads it; roles change by migration (V7.30, D62-1).
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string $scope platform / organization / building
 * @property bool $requires_mfa
 */
class Role extends Model
{
    use HasLifecycle, SoftDeletes;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['requires_mfa' => 'boolean'];
    }
}
