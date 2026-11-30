<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Ending a building membership (owner decision D69, design V7.34).
 * Measured before: the access check ran on every UPDATE and wanted an active
 * organization membership, so the building membership of a suspended or
 * revoked member could not be ended.
 *
 * The check runs on INSERT and on an UPDATE that leaves the row active or
 * changes its building or membership; moving it to any other status passes.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->replace(<<<'SQL'
              IF TG_OP = 'UPDATE' AND NEW.status <> 'active'
                 AND NEW.building_id = OLD.building_id
                 AND NEW.organization_membership_id = OLD.organization_membership_id THEN
                RETURN NEW;
              END IF;
            SQL);
    }

    public function down(): void
    {
        $this->replace('');
    }

    /**
     * @param  literal-string  $ending  the early return for an ended row, or nothing
     */
    private function replace(string $ending): void
    {
        DB::unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION validate_building_membership_access()
            RETURNS TRIGGER LANGUAGE plpgsql AS \$\$
            DECLARE membership_org BIGINT;
            BEGIN
            {$ending}
              SELECT organization_id INTO membership_org
                FROM organization_memberships WHERE id = NEW.organization_membership_id AND status = 'active';
              IF membership_org IS NULL THEN
                RAISE EXCEPTION 'An active organization membership is required';
              END IF;
              IF NOT EXISTS (SELECT 1 FROM buildings WHERE id = NEW.building_id) THEN
                RAISE EXCEPTION 'Building does not exist';
              END IF;
              IF NOT organization_can_access_building(membership_org, NEW.building_id) THEN
                RAISE EXCEPTION 'Organization has no active grant for this building';
              END IF;
              RETURN NEW;
            END; \$\$;
            SELECT adopt_integrity_check('validate_building_membership_access()');
            SQL);
    }
};
