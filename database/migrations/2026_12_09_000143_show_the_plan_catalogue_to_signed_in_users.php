<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The plan catalogue under row-level security (owner decision D75-7, design
 * V7.40). Measured before (5D-0, P6): any member, and the application login
 * without a context, read every plan, draft version, price and template.
 *
 * - Plans and versions that are offered or retired (not draft) are read by
 *   any signed-in user (app.user_id set), so a tenant admin sees the own plan
 *   and what else is sold; their features follow the version.
 * - Drafts and the default feature templates only with
 *   platform.catalogue.manage, which every write needs as well (the
 *   permission rule of V7.36 still speaks first).
 * - Nothing without a user context. The integrity lookups (entitlements,
 *   organization directory, subscription checks) read as gasflow_integrity.
 */
return new class extends Migration
{
    private const TABLES = ['saas_plans', 'plan_versions', 'plan_features', 'plan_feature_templates'];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE POLICY saas_plans_scope ON saas_plans
              USING ((SELECT app_current_user_has_permission('platform.catalogue.manage'))
                     OR (app_current_user_id() IS NOT NULL AND status <> 'draft'))
              WITH CHECK ((SELECT app_current_user_has_permission('platform.catalogue.manage')));

            CREATE POLICY plan_versions_scope ON plan_versions
              USING ((SELECT app_current_user_has_permission('platform.catalogue.manage'))
                     OR (app_current_user_id() IS NOT NULL AND status <> 'draft'))
              WITH CHECK ((SELECT app_current_user_has_permission('platform.catalogue.manage')));

            -- A feature is seen with its version (that table's policy applies inside).
            CREATE POLICY plan_features_scope ON plan_features
              USING (EXISTS (SELECT 1 FROM plan_versions pv WHERE pv.id = plan_features.plan_version_id))
              WITH CHECK ((SELECT app_current_user_has_permission('platform.catalogue.manage')));

            CREATE POLICY plan_feature_templates_scope ON plan_feature_templates
              USING ((SELECT app_current_user_has_permission('platform.catalogue.manage')));

            ALTER TABLE saas_plans ENABLE ROW LEVEL SECURITY;
            ALTER TABLE saas_plans FORCE ROW LEVEL SECURITY;
            ALTER TABLE plan_versions ENABLE ROW LEVEL SECURITY;
            ALTER TABLE plan_versions FORCE ROW LEVEL SECURITY;
            ALTER TABLE plan_features ENABLE ROW LEVEL SECURITY;
            ALTER TABLE plan_features FORCE ROW LEVEL SECURITY;
            ALTER TABLE plan_feature_templates ENABLE ROW LEVEL SECURITY;
            ALTER TABLE plan_feature_templates FORCE ROW LEVEL SECURITY;
            SQL);
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            DB::unprepared(<<<SQL
                ALTER TABLE {$table} NO FORCE ROW LEVEL SECURITY;
                ALTER TABLE {$table} DISABLE ROW LEVEL SECURITY;
                DROP POLICY IF EXISTS {$table}_scope ON {$table};
                SQL);
        }
    }
};
