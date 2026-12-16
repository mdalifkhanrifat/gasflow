<?php

namespace App\Services\Lifecycle\RecycleBin;

use App\Exceptions\Lifecycle\LifecycleViolation;
use App\Services\Lifecycle\LifecycleWrite;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Database\RecordNotFoundException;

/**
 * Brings a hidden row back (is_deleted = false). The database clears deleted_at,
 * re-derives is_active from the status and records who restored it and why.
 *
 * The record key is the one the trails use: "12", "bkash", or "3:7" for a
 * composite primary key (lifecycle_record_key()).
 */
final class RestoreHiddenRecord
{
    /** SQLSTATE class of integrity constraint violations. */
    private const string INTEGRITY_CLASS = '23';

    /** How lifecycle_guard_hidden_parent() refuses a row under a hidden parent (V7.47). */
    private const string HIDDEN_PARENT = 'cannot be added or restored:';

    public function __construct(
        private readonly RecycleBin $recycleBin,
        private readonly ConnectionInterface $connection,
    ) {}

    /**
     * @throws RecordNotFoundException when the table is outside the recycle bin or the row is not hidden
     * @throws LifecycleViolation when the database refuses the restore, also when
     *                            another row now holds its place (a unique, exclusion,
     *                            foreign key or check constraint, SQLSTATE class 23)
     *                            or the record it belongs to is hidden
     */
    public function handle(string $entity, string $recordKey, ?string $reason = null): void
    {
        $where = $this->keyConditions($entity, $recordKey);

        try {
            $restored = LifecycleWrite::withReason(
                $this->connection,
                $reason,
                fn (): int => $this->connection->table($entity)
                    ->where($where)
                    ->where('is_deleted', true)
                    ->update(['is_deleted' => false]),
            );
        } catch (QueryException $exception) {
            if (! str_starts_with((string) $exception->getCode(), self::INTEGRITY_CLASS)) {
                throw $exception;
            }

            throw LifecycleViolation::withMessages([LifecycleViolation::FIELD => __('lifecycle.restore_conflict')]);
        } catch (LifecycleViolation $violation) {
            if (! str_contains((string) $violation->validator->errors()->first(LifecycleViolation::FIELD), self::HIDDEN_PARENT)) {
                throw $violation;
            }

            throw LifecycleViolation::withMessages([LifecycleViolation::FIELD => __('lifecycle.restore_parent_hidden')]);
        }

        if ($restored === 0) {
            throw new RecordNotFoundException("No hidden row [{$recordKey}] in [{$entity}].");
        }
    }

    /**
     * @return array<string, string>
     */
    private function keyConditions(string $entity, string $recordKey): array
    {
        $columns = $this->recycleBin->primaryKey($entity);
        // Only composite keys are joined with ":"; a single key value may contain ":".
        $values = count($columns) === 1 ? [$recordKey] : explode(':', $recordKey);

        if (count($values) !== count($columns)) {
            throw new RecordNotFoundException("[{$recordKey}] is not a valid key for [{$entity}].");
        }

        return array_combine($columns, $values);
    }
}
