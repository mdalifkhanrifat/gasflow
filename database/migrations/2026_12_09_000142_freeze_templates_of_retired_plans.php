<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A retired plan's default features stay as they were (owner decision D75,
 * P4f, design V7.40). Measured before (5D-0, P4f): a retired plan's
 * template could still be changed. Templates of draft and offered plans
 * stay editable (platform.catalogue.manage).
 */
return new class extends Migration
{
    public function up(): void
    {
        LifecycleSchema::freezeWhenParentClosed('plan_feature_templates', parent: 'saas_plans',
            foreignKey: 'saas_plan_id', closedStatuses: ['retired']);
    }

    public function down(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS trg_plan_feature_templates_closed_parent ON plan_feature_templates');
    }
};
