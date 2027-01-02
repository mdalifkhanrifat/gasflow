<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\IntegrityChecks;

/*
 * Integrity checks run as gasflow_integrity (decision D52): a trigger that
 * reads another table must see every row it compares, whatever row-level
 * security hides from the caller. The role writes only where a decision says
 * so: a grant that ends ends its grantee's placements (D72, V7.35), and the
 * idle sweep expires access sessions (D74, V7.38).
 */

const INTEGRITY_WRITERS = ['end_placements_after_grant', 'expire_building_access_grants', 'expire_idle_access_sessions', 'open_guest_link'];

/**
 * Not a check: it writes the journal of a source as whoever wrote the source
 * (V7.76). As gasflow_integrity it would pass row-level security and the
 * rules of validate_journal_source(); what it misses ledger_gaps() lists.
 */
const CALLER_WRITERS = ['settle_ledger_of_source'];

describe('integrity checks', function () {
    it('runs every trigger function that reads another table as the integrity role', function () {
        // Arrange
        $checks = IntegrityChecks::readingTriggerFunctions();

        // Act
        $wrong = DB::table('pg_proc')
            ->whereRaw("pronamespace = 'public'::regnamespace")
            ->whereIn('proname', $checks)
            ->whereNotIn('proname', CALLER_WRITERS)
            ->where(fn ($query) => $query
                ->whereRaw("proowner <> 'gasflow_integrity'::regrole")
                ->orWhere('prosecdef', false)
                ->orWhereRaw("proconfig is distinct from array['search_path=public, pg_temp']"))
            ->pluck('proname');

        // Assert
        expect($wrong->all())->toBe([]);
    });

    it('finds checks that read directly, through a dynamic table or through a helper', function () {
        // Act
        $checks = IntegrityChecks::readingTriggerFunctions();

        // Assert
        expect($checks)->toContain('validate_notification_scope', 'lifecycle_guard_closed_parent', 'validate_setup_task_assignee')
            ->not->toContain('lifecycle_guard', 'lifecycle_log_change', 'lifecycle_guard_frozen_columns');
    });

    it('gives the integrity role nothing but read-only checks and lookups besides its writers', function () {
        // Arrange
        $checks = IntegrityChecks::readingTriggerFunctions();

        // Act: a lookup is a STABLE function that is not a trigger (D59)
        $others = DB::table('pg_proc')
            ->whereRaw("proowner = 'gasflow_integrity'::regrole")
            ->whereNotIn('proname', [...$checks, ...INTEGRITY_WRITERS])
            ->where(fn ($query) => $query
                ->whereRaw("prorettype = 'trigger'::regtype")
                ->orWhere('provolatile', 'v'))
            ->pluck('proname');

        // Assert
        expect($others->all())->toBe([]);
    });

    it('tells a check that updates through an alias from a read-only one', function () {
        // Act
        $checks = IntegrityChecks::readingTriggerFunctions();

        // Assert
        expect($checks)->not->toContain('end_placements_after_grant');
    });

    it('lets the integrity role change only the status and end of a building membership and an access session and the uses of a guest link besides locks', function () {
        // Act
        $columns = array_map(fn ($row) => $row->col, DB::select(<<<'SQL'
            SELECT c.relname || '.' || a.attname AS col
              FROM pg_attribute a JOIN pg_class c ON c.oid = a.attrelid
             WHERE c.relnamespace = 'public'::regnamespace AND c.relkind IN ('r', 'p')
               AND a.attnum > 0 AND NOT a.attisdropped AND a.attname <> 'id'
               AND has_column_privilege('gasflow_integrity', c.oid, a.attnum, 'UPDATE')
             ORDER BY 1
            SQL));

        // Assert
        expect($columns)->toBe([
            'access_sessions.end_reason', 'access_sessions.ended_at', 'access_sessions.status', 'building_access_grants.status',
            'building_memberships.status', 'building_memberships.valid_to', 'guest_access_links.last_used_at', 'guest_access_links.use_count',
        ]);
    });

    it('lets the integrity role lock the rows its checks lock', function () {
        // Act
        $unlockable = DB::table(DB::raw(<<<'SQL'
            (SELECT DISTINCT split_part(encode(t.tgargs, 'escape'), '\000', 1) AS locked
               FROM pg_trigger t JOIN pg_proc p ON p.oid = t.tgfoid
              WHERE p.proname IN ('lifecycle_guard_closed_parent', 'lifecycle_guard_parent_status',
                                  'lifecycle_guard_parent_frozen_columns', 'lifecycle_guard_children_status',
                                  'lifecycle_guard_required_children')
             UNION SELECT unnest(array['invoices', 'payments', 'licenses'])) locks
            SQL))
            ->whereRaw("not has_column_privilege('gasflow_integrity', locked::regclass, 'id', 'UPDATE')")
            ->pluck('locked');

        // Assert
        expect($unlockable->all())->toBe([]);
    });
});

describe('adopting a check', function () {
    beforeEach(function () {
        $this->owner = DB::connection('pgsql_migrations');
        $this->owner->beginTransaction();
    });

    afterEach(function () {
        $this->owner->rollBack();
    });

    it('hands a trigger function to the integrity role', function () {
        // Arrange
        $this->owner->unprepared(
            'CREATE FUNCTION integrity_test_check() RETURNS TRIGGER LANGUAGE plpgsql AS $$ BEGIN RETURN NEW; END; $$',
        );

        // Act
        $this->owner->select("select adopt_integrity_check('integrity_test_check()')");

        // Assert
        $function = $this->owner->selectOne(
            "select proowner::regrole::text as owner, prosecdef, proconfig from pg_proc where proname = 'integrity_test_check'",
        );
        expect($function->owner)->toBe('gasflow_integrity')
            ->and($function->prosecdef)->toBeTrue()
            ->and($function->proconfig)->toBe('{"search_path=public, pg_temp"}');
    });

    it('refuses a function that is not a trigger', function () {
        // Act & Assert
        expect(fn () => $this->owner->select("select adopt_integrity_check('app_current_user_id()')"))
            ->toThrow(QueryException::class, 'app_current_user_id() is not a trigger function');
    });

    it('lets the integrity role lock the table a parent or children rule locks', function (string $locked, Closure $declare) {
        // Arrange
        $this->owner->unprepared("REVOKE UPDATE (id) ON {$locked} FROM gasflow_integrity");

        // Act
        $declare();

        // Assert
        $lockable = $this->owner->selectOne(
            "select has_column_privilege('gasflow_integrity', ?::regclass, 'id', 'UPDATE') as lockable", [$locked],
        )->lockable;
        expect($lockable)->toBeTrue();
    })->with([
        'freezeWhenParentClosed' => ['lifecycle_test_periods', fn () => LifecycleSchema::freezeWhenParentClosed(
            'lifecycle_test_period_lines', parent: 'lifecycle_test_periods', foreignKey: 'period_id',
            closedStatuses: ['locked'], connection: 'pgsql_migrations')],
        'refuseNewChildrenWhenParentClosed' => ['lifecycle_test_batches', fn () => LifecycleSchema::refuseNewChildrenWhenParentClosed(
            'lifecycle_test_batch_items', parent: 'lifecycle_test_batches', foreignKey: 'batch_id',
            closedStatuses: ['closed'], connection: 'pgsql_migrations')],
        'requireParentStatus' => ['lifecycle_test_batches', fn () => LifecycleSchema::requireParentStatus(
            'lifecycle_test_batch_items', parent: 'lifecycle_test_batches', foreignKey: 'batch_id',
            parentStatuses: ['open'], connection: 'pgsql_migrations')],
        'requireChildrenStatus' => ['lifecycle_test_batch_items', fn () => LifecycleSchema::requireChildrenStatus(
            'lifecycle_test_batches', child: 'lifecycle_test_batch_items', foreignKey: 'batch_id',
            whenStatuses: ['cancelled'], childStatuses: ['void'], connection: 'pgsql_migrations')],
        'freezeColumnsWithParent' => ['lifecycle_test_batches', fn () => LifecycleSchema::freezeColumnsWithParent(
            'lifecycle_test_batch_items', parent: 'lifecycle_test_batches', foreignKey: 'batch_id',
            columns: ['amount'], closedStatuses: ['cancelled'], connection: 'pgsql_migrations')],
    ]);
});

describe('integrity lookups (D59, D61, D62, D63, D73)', function () {
    it('run as definers with a fixed search path', function () {
        // Act
        $wrong = DB::table('pg_proc')
            ->whereRaw("proowner = 'gasflow_integrity'::regrole and prorettype <> 'trigger'::regtype")
            ->where(fn ($query) => $query
                ->where('prosecdef', false)
                ->orWhereRaw("proconfig is distinct from array['search_path=public, pg_temp']"))
            ->pluck('proname');

        // Assert
        expect($wrong->all())->toBe([]);
    });

    it('are the sign-in, platform staff, staff switch, permission, two-factor, grantee, grant partner, entitlement, organization, gas vendor directory, billed customer and customer bill lookups', function () {
        // Act
        $lookups = DB::table('pg_proc')
            ->whereRaw("proowner = 'gasflow_integrity'::regrole and prorettype <> 'trigger'::regtype and provolatile <> 'v'")
            ->orderBy('proname')
            ->pluck('proname');

        // Assert
        expect($lookups->all())->toBe([
            'access_grant_partner', 'app_current_user_has_platform_role', 'app_current_user_is_platform_admin',
            'app_current_user_permissions', 'app_current_user_requires_mfa', 'auth_user_id_for_email', 'billed_customers', 'building_features', 'customer_bill_accounts', 'customer_contact', 'customer_reminders_due', 'gas_vendor_directory', 'installation_usage',
            'organization_id_for_public_id', 'platform_organization_buildings', 'platform_organization_directory', 'platform_subscription_buildings',
            'platform_switch_organization_id', 'platform_written_changes',
        ]);
    });
});

describe('integrity tasks (D74)', function () {
    it('are the two sweeps and the opening of a guest link', function () {
        // Act
        $tasks = DB::table('pg_proc')
            ->whereRaw("proowner = 'gasflow_integrity'::regrole and prorettype <> 'trigger'::regtype and provolatile = 'v'")
            ->orderBy('proname')
            ->pluck('proname');

        // Assert
        expect($tasks->all())->toBe(['expire_building_access_grants', 'expire_idle_access_sessions', 'open_guest_link']);
    });
});

describe('adopting a task', function () {
    beforeEach(function () {
        $this->owner = DB::connection('pgsql_migrations');
        $this->owner->beginTransaction();
    });

    afterEach(function () {
        $this->owner->rollBack();
    });

    it('hands a writing function to the integrity role', function () {
        // Arrange
        $this->owner->unprepared('CREATE FUNCTION integrity_test_task() RETURNS BIGINT LANGUAGE sql AS $$ SELECT 1::bigint $$');

        // Act
        $this->owner->select("select adopt_integrity_task('integrity_test_task()')");

        // Assert
        $function = $this->owner->selectOne(
            "select proowner::regrole::text as owner, prosecdef, proconfig from pg_proc where proname = 'integrity_test_task'",
        );
        expect($function->owner)->toBe('gasflow_integrity')
            ->and($function->prosecdef)->toBeTrue()
            ->and($function->proconfig)->toBe('{"search_path=public, pg_temp"}');
    });

    it('refuses a function that only reads', function () {
        // Arrange
        $this->owner->unprepared('CREATE FUNCTION integrity_test_reader() RETURNS BIGINT LANGUAGE sql STABLE AS $$ SELECT 1::bigint $$');

        // Act & Assert
        expect(fn () => $this->owner->select("select adopt_integrity_task('integrity_test_reader()')"))
            ->toThrow(QueryException::class, 'integrity_test_reader() does not write');
    });

    it('refuses a trigger function', function () {
        // Act & Assert
        expect(fn () => $this->owner->select("select adopt_integrity_task('lifecycle_guard()')"))
            ->toThrow(QueryException::class, 'lifecycle_guard() is a trigger function');
    });
});

describe('adopting a lookup', function () {
    beforeEach(function () {
        $this->owner = DB::connection('pgsql_migrations');
        $this->owner->beginTransaction();
    });

    afterEach(function () {
        $this->owner->rollBack();
    });

    it('hands a stable function to the integrity role', function () {
        // Arrange
        $this->owner->unprepared('CREATE FUNCTION integrity_test_lookup() RETURNS BIGINT LANGUAGE sql STABLE AS $$ SELECT 1::bigint $$');

        // Act
        $this->owner->select("select adopt_integrity_lookup('integrity_test_lookup()')");

        // Assert
        $function = $this->owner->selectOne(
            "select proowner::regrole::text as owner, prosecdef, proconfig from pg_proc where proname = 'integrity_test_lookup'",
        );
        expect($function->owner)->toBe('gasflow_integrity')
            ->and($function->prosecdef)->toBeTrue()
            ->and($function->proconfig)->toBe('{"search_path=public, pg_temp"}');
    });

    it('refuses a function that may write', function () {
        // Arrange
        $this->owner->unprepared('CREATE FUNCTION integrity_test_writer() RETURNS BIGINT LANGUAGE sql AS $$ SELECT 1::bigint $$');

        // Act & Assert
        expect(fn () => $this->owner->select("select adopt_integrity_lookup('integrity_test_writer()')"))
            ->toThrow(QueryException::class, 'integrity_test_writer() is VOLATILE');
    });

    it('refuses a trigger function', function () {
        // Act & Assert
        expect(fn () => $this->owner->select("select adopt_integrity_lookup('lifecycle_guard()')"))
            ->toThrow(QueryException::class, 'lifecycle_guard() is a trigger function');
    });
});

describe('integrity helpers', function () {
    it('cannot be called by the runtime role', function (string $call) {
        // Act & Assert
        expect(fn () => DB::select($call))->toThrow(QueryException::class, 'permission denied for function');
    })->with([
        "select adopt_integrity_check('lifecycle_guard()')",
        "select lifecycle_allow_integrity_lock('invoices')",
        "select adopt_integrity_lookup('app_current_user_id()')",
        "select adopt_integrity_task('app_current_user_id()')",
    ]);
});
