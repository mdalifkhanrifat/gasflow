<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * An audit entry's actor is the user of the request that writes it (owner
 * decision D61-3, design V7.29). Before, any user could be named, or none:
 * a platform staff switch could be recorded as someone else's (measured).
 */
return new class extends Migration
{
    public function up(): void
    {
        LifecycleSchema::actorFromContext('audit_logs', 'actor_user_id');
    }

    public function down(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS trg_audit_logs_actor_actor_user_id ON audit_logs');
    }
};
