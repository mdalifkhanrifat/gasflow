<?php

/**
 * Occupancy history of a flat (design V7.49): an occupancy moves from active
 * to ended or cancelled, keeps its type and first day, gets its last day
 * once, and is not added under a deleted flat or customer.
 */

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

describe('an occupancy', function () {
    it('keeps its type and first day', function (string $column, string $value) {
        // Arrange
        $id = TestRecords::occupancy(TestRecords::flat(), '2026-01-01');

        // Act & Assert
        expect(fn () => DB::table('flat_occupancies')->where('id', $id)->update([$column => $value]))
            ->toThrow(QueryException::class, "{$column} can no longer change");
    })->with([
        'type' => ['occupancy_type', 'owner'],
        'first day' => ['valid_from', '2025-06-01'],
    ]);

    it('gets its last day once', function (?string $value) {
        // Arrange
        $id = TestRecords::occupancy(TestRecords::flat(), '2026-01-01');
        DB::table('flat_occupancies')->where('id', $id)->update(['valid_to' => '2026-03-31']);

        // Act & Assert
        expect(fn () => DB::table('flat_occupancies')->where('id', $id)->update(['valid_to' => $value]))
            ->toThrow(QueryException::class, 'valid_to is written once');
    })->with(['rewritten' => '2026-05-31', 'cleared' => null]);

    it('is ended while active', function () {
        // Arrange
        $id = TestRecords::occupancy(TestRecords::flat(), '2026-01-01');

        // Act
        DB::table('flat_occupancies')->where('id', $id)->update(['valid_to' => '2026-06-30', 'status' => 'ended']);

        // Assert
        expect(DB::table('flat_occupancies')->where('id', $id)->value('status'))->toBe('ended');
    });

    it('is not reopened once ended or cancelled', function (string $status) {
        // Arrange
        $id = TestRecords::occupancy(TestRecords::flat(), '2025-01-01', ['valid_to' => '2025-12-31']);
        DB::table('flat_occupancies')->where('id', $id)->update(['status' => $status]);

        // Act & Assert
        expect(fn () => DB::table('flat_occupancies')->where('id', $id)->update(['status' => 'active']))
            ->toThrow(QueryException::class, "Status transition {$status} -> active is not allowed");
    })->with(['ended', 'cancelled']);

    it('is not added under a deleted flat', function () {
        // Arrange
        $flatId = TestRecords::flat(overrides: ['is_deleted' => true, 'is_active' => false, 'deleted_at' => now()]);

        // Act & Assert
        expect(fn () => TestRecords::occupancy($flatId, '2026-01-01'))
            ->toThrow(QueryException::class, "flats {$flatId} is deleted");
    });

    it('is not added for a deleted customer', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        $flatId = TestRecords::flat(TestRecords::building($organizationId));
        $customerId = TestRecords::customer($organizationId, ['is_deleted' => true, 'is_active' => false, 'deleted_at' => now()]);

        // Act & Assert
        expect(fn () => TestRecords::occupancy($flatId, '2026-01-01', ['customer_id' => $customerId]))
            ->toThrow(QueryException::class, "customers {$customerId} is deleted");
    });
});
