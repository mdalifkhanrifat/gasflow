<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Three Phase 4E follow-ups (owner decision D66, design V7.33):
 *
 * - organization_id_for_public_id(public_id): an integrity lookup giving
 *   the id of a non-deleted organization to any signed-in user, so a
 *   building owner names the grantee of an access grant (row-level security
 *   hides every other organization). Only the id; a ULID cannot be guessed,
 *   and the grantee tells the owner its public id.
 * - platform.super_admin holds membership.view: switched into an
 *   organization (only reading, D62-4) the super admin sees its members, to
 *   find the one whose two-factor to reset.
 * - Memberships may go revoked -> invited (membership.invite): a removed
 *   member is invited again on the same row; the history stays in the
 *   status log.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION organization_id_for_public_id(p_public_id TEXT) RETURNS BIGINT LANGUAGE sql STABLE AS $$
              SELECT o.id FROM organizations o
               WHERE o.public_id = p_public_id AND NOT o.is_deleted
                 AND app_current_user_id() IS NOT NULL
            $$;
            REVOKE EXECUTE ON FUNCTION organization_id_for_public_id(TEXT) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION organization_id_for_public_id(TEXT) TO gasflow_app;
            SELECT adopt_integrity_lookup('organization_id_for_public_id(text)');

            INSERT INTO role_permissions(role_id, permission_id)
            SELECT r.id, p.id FROM roles r, permissions p
             WHERE r.code = 'platform.super_admin' AND p.code = 'membership.view';

            INSERT INTO status_transitions (entity_name, from_code, to_code, permission_code)
            VALUES ('organization_memberships', 'revoked', 'invited', 'membership.invite');
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DELETE FROM status_transitions WHERE entity_name = 'organization_memberships' AND from_code = 'revoked' AND to_code = 'invited';
            DELETE FROM role_permissions
             WHERE role_id = (SELECT id FROM roles WHERE code = 'platform.super_admin')
               AND permission_id = (SELECT id FROM permissions WHERE code = 'membership.view');
            DROP FUNCTION IF EXISTS organization_id_for_public_id(TEXT);
            SQL);
    }
};
