<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * TOTP two-factor sign-in with Fortify (owner decision D63 Q1, design V7.31).
 *
 * Fortify keeps the secret and the recovery codes encrypted by Laravel
 * (text), and the moment the user confirmed the secret with a first code.
 * The design's mfa_enabled becomes a generated column of that moment, so
 * it can never disagree. A confirmed secret needs the secret, and the
 * secret and its recovery codes come and go together. Both secrets are kept
 * out of the activity trail.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE users
              ADD COLUMN two_factor_secret TEXT,
              ADD COLUMN two_factor_recovery_codes TEXT,
              ADD COLUMN two_factor_confirmed_at TIMESTAMPTZ,
              DROP COLUMN mfa_enabled;
            ALTER TABLE users
              ADD COLUMN mfa_enabled BOOLEAN GENERATED ALWAYS AS (two_factor_confirmed_at IS NOT NULL) STORED,
              ADD CONSTRAINT ck_users_two_factor_confirmed_secret
                CHECK (two_factor_confirmed_at IS NULL OR two_factor_secret IS NOT NULL),
              ADD CONSTRAINT ck_users_two_factor_recovery_codes
                CHECK ((two_factor_secret IS NULL) = (two_factor_recovery_codes IS NULL));

            UPDATE lifecycle_entities
            SET redacted_columns = '{password,remember_token,two_factor_secret,two_factor_recovery_codes}'
            WHERE entity_name = 'users';
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            UPDATE lifecycle_entities SET redacted_columns = '{password,remember_token}' WHERE entity_name = 'users';

            ALTER TABLE users
              DROP CONSTRAINT IF EXISTS ck_users_two_factor_recovery_codes,
              DROP CONSTRAINT IF EXISTS ck_users_two_factor_confirmed_secret,
              DROP COLUMN mfa_enabled,
              DROP COLUMN two_factor_confirmed_at,
              DROP COLUMN two_factor_recovery_codes,
              DROP COLUMN two_factor_secret;
            ALTER TABLE users ADD COLUMN mfa_enabled BOOLEAN NOT NULL DEFAULT FALSE;
            SQL);
    }
};
