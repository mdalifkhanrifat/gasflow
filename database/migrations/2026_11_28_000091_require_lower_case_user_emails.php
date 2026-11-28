<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * One account per email address (owner decision D59, design V7.27): emails are
 * stored in lower case, so the unique key covers every spelling and sign-in,
 * which lowercases what the user types, finds the account.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE users ADD CONSTRAINT ck_users_email_lower_case CHECK (email = lower(email))');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS ck_users_email_lower_case');
    }
};
