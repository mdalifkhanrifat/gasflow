<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The last two Phase 4E decisions (owner decision D65-5 and D65-6, design
 * V7.32):
 *
 * - platform.two_factor_reset (platform super admin): reset the two-factor
 *   sign-in of a user who lost the authenticator and every recovery code.
 *   The application checks the super admin and writes the reset as that
 *   user, like a password reset (users are changed only by themselves).
 * - organization_memberships.invited_by comes from the request
 *   (actorFromContext): nobody records an invitation as someone else's.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            INSERT INTO permissions(code, description) VALUES
              ('platform.two_factor_reset', 'Reset the two-factor sign-in of a user who lost it');
            INSERT INTO role_permissions(role_id, permission_id)
            SELECT r.id, p.id FROM roles r, permissions p
             WHERE r.code = 'platform.super_admin' AND p.code = 'platform.two_factor_reset';
            SQL);

        LifecycleSchema::actorFromContext('organization_memberships', 'invited_by');
    }

    /**
     * The matrix row is a hard-deleted pivot; the lifecycle guard would keep
     * the permission code taken, so the owner switches it off for it.
     */
    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_organization_memberships_actor_invited_by ON organization_memberships;
            DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions WHERE code = 'platform.two_factor_reset');
            ALTER TABLE permissions DISABLE TRIGGER trg_00_lifecycle_guard;
            DELETE FROM permissions WHERE code = 'platform.two_factor_reset';
            ALTER TABLE permissions ENABLE TRIGGER trg_00_lifecycle_guard;
            SQL);
    }
};
