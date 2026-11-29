<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A membership's roles come only from membership_roles (owner decision D58
 * Q3, design V7.29). The free-text organization_memberships.membership_role
 * said the same thing a second way, unchecked against the roles catalogue.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE organization_memberships DROP COLUMN membership_role');
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE organization_memberships ADD COLUMN membership_role VARCHAR(40) NOT NULL DEFAULT 'member';
            ALTER TABLE organization_memberships ALTER COLUMN membership_role DROP DEFAULT;
            SQL);
    }
};
