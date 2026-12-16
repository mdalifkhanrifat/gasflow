<?php

/**
 * Setup task progress and pipeline zones (design V7.50): a task follows its
 * transitions, completing it stamps the time and the current user once
 * (LifecycleSchema::stampActorWhenStatus()), and a zone keeps its open tasks.
 */

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

function moveSetupTask(int $taskId, array $values): void
{
    DB::table('building_setup_tasks')->where('id', $taskId)->update($values);
}

function setupTaskRow(int $taskId): object
{
    return DB::table('building_setup_tasks')->where('id', $taskId)->first();
}

describe('a setup task', function () {
    it('moves forward to completion', function (array $path) {
        // Arrange
        setDatabaseContext(['user_id' => TestRecords::user()]);
        $taskId = TestRecords::setupTask();

        // Act
        foreach ($path as $status) {
            moveSetupTask($taskId, ['status' => $status]);
        }

        // Assert
        expect(setupTaskRow($taskId)->status)->toBe('completed');
    })->with([
        'straight' => [['completed']],
        'through work' => [['in_progress', 'completed']],
        'unblocked' => [['blocked', 'in_progress', 'completed']],
    ]);

    it('is not reopened once completed or cancelled', function (string $status) {
        // Arrange
        setDatabaseContext(['user_id' => TestRecords::user()]);
        $taskId = TestRecords::setupTask();
        moveSetupTask($taskId, ['status' => $status]);

        // Act & Assert
        expect(fn () => moveSetupTask($taskId, ['status' => 'in_progress']))
            ->toThrow(QueryException::class, "Status transition {$status} -> in_progress is not allowed");
    })->with(['completed', 'cancelled']);

    it('is not completed while blocked', function () {
        // Arrange
        $taskId = TestRecords::setupTask();
        moveSetupTask($taskId, ['status' => 'blocked']);

        // Act & Assert
        expect(fn () => moveSetupTask($taskId, ['status' => 'completed']))
            ->toThrow(QueryException::class, 'Status transition blocked -> completed is not allowed');
    });
});

describe('completing a setup task', function () {
    it('stamps the time and the current user', function () {
        // Arrange
        $userId = TestRecords::user();
        setDatabaseContext(['user_id' => $userId]);
        $taskId = TestRecords::setupTask();

        // Act
        moveSetupTask($taskId, ['status' => 'completed']);

        // Assert
        $row = setupTaskRow($taskId);
        expect([$row->completed_at !== null, $row->completed_by])->toBe([true, $userId]);
    });

    it('refuses another user as the person', function () {
        // Arrange
        $userId = TestRecords::user();
        $otherId = TestRecords::user();
        setDatabaseContext(['user_id' => $userId]);
        $taskId = TestRecords::setupTask();

        // Act & Assert
        expect(fn () => moveSetupTask($taskId, ['status' => 'completed', 'completed_by' => $otherId]))
            ->toThrow(QueryException::class, "building_setup_tasks {$taskId}: completed_by must be the current user ({$userId}), not user {$otherId}");
    });

    it('keeps its time and person, written once', function (string $column, Closure $value) {
        // Arrange
        setDatabaseContext(['user_id' => TestRecords::user()]);
        $taskId = TestRecords::setupTask();
        moveSetupTask($taskId, ['status' => 'completed']);

        // Act & Assert
        expect(fn () => moveSetupTask($taskId, [$column => $value()]))
            ->toThrow(QueryException::class, "{$column} is written once");
    })->with([
        'time' => ['completed_at', fn () => fn () => '2026-01-01 00:00:00+00'],
        'person' => ['completed_by', fn () => fn () => TestRecords::user()],
    ]);
});

describe('a pipeline zone', function () {
    it('with an open task is not hidden', function (string $status) {
        // Arrange
        $buildingId = TestRecords::building();
        $zoneId = TestRecords::pipelineZone($buildingId);
        moveSetupTask(TestRecords::setupTask($buildingId, ['pipeline_zone_id' => $zoneId]), ['status' => $status]);

        // Act & Assert
        expect(fn () => DB::table('pipeline_zones')->where('id', $zoneId)->delete())
            ->toThrow(QueryException::class, "pipeline_zones {$zoneId} cannot be deleted: it still has 1 building_setup_tasks");
    })->with(['pending', 'in_progress', 'blocked']);

    it('with only closed tasks is hidden', function () {
        // Arrange
        $buildingId = TestRecords::building();
        $zoneId = TestRecords::pipelineZone($buildingId);
        moveSetupTask(TestRecords::setupTask($buildingId, ['pipeline_zone_id' => $zoneId]), ['status' => 'cancelled']);

        // Act
        DB::table('pipeline_zones')->where('id', $zoneId)->delete();

        // Assert
        expect((bool) DB::table('pipeline_zones')->where('id', $zoneId)->value('is_deleted'))->toBeTrue();
    });

    it('gets no task once hidden', function () {
        // Arrange
        $buildingId = TestRecords::building();
        $zoneId = TestRecords::pipelineZone($buildingId);
        DB::table('pipeline_zones')->where('id', $zoneId)->delete();

        // Act & Assert
        expect(fn () => TestRecords::setupTask($buildingId, ['pipeline_zone_id' => $zoneId]))
            ->toThrow(QueryException::class, 'is deleted');
    });
});

describe('the actor stamp rule', function () {
    it('refuses a wrong table, column or status list', function (string $table, string $column, array $statuses, string $error) {
        // Arrange
        $owner = DB::connection('pgsql_migrations');
        $owner->beginTransaction();

        // Act & Assert
        try {
            expect(fn () => LifecycleSchema::stampActorWhenStatus($table, $column, $statuses, connection: 'pgsql_migrations'))
                ->toThrow(QueryException::class, $error);
        } finally {
            $owner->rollBack();
        }
    })->with([
        'unregistered table' => ['nope', 'completed_by', ['completed'], 'Table nope is not registered in lifecycle_entities'],
        'not a user column' => ['building_setup_tasks', 'title', ['completed'], 'Table building_setup_tasks has no BIGINT column title'],
        'lifecycle column' => ['building_setup_tasks', 'updated_by', ['completed'], 'Lifecycle columns are stamped by the lifecycle rules: updated_by'],
        'no status' => ['building_setup_tasks', 'completed_by', [], 'Name at least one status for the stamp of building_setup_tasks.completed_by'],
        'unknown status' => ['building_setup_tasks', 'completed_by', ['done'], 'Status done is not defined for building_setup_tasks'],
    ]);

    it('is not open to the runtime role', function () {
        // Arrange: the app connection

        // Act & Assert
        expect(fn () => DB::select("select lifecycle_stamp_actor_when_status('building_setup_tasks', 'completed_by', '{completed}')"))
            ->toThrow(QueryException::class, 'permission denied for function lifecycle_stamp_actor_when_status');
    });
});
