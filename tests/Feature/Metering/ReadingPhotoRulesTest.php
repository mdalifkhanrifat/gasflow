<?php

/**
 * Phase 7F-1 (design V7.57): a stored file never changes, names who uploaded
 * it, and proves a reading of its own building until that is decided.
 */

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

describe('a stored file', function () {
    it('never changes', function (string $column, Closure $value) {
        // Arrange
        $this->tenantId = TestRecords::organization();
        $row = ['building_id' => TestRecords::building($this->tenantId), 'tenant_organization_id' => $this->tenantId];
        setDatabaseContext(['user_id' => TestRecords::user()]);
        $id = TestRecords::attachment($row);
        $change = [$column => $value->call($this)];

        // Act & Assert
        expect(fn () => DB::table('attachments')->where('id', $id)->update($change))
            ->toThrow(QueryException::class, "{$column} can no longer change");
    })->with([
        'its organization' => ['tenant_organization_id', fn () => null],
        'its building' => ['building_id', fn () => TestRecords::building($this->tenantId)],
        'its uploader' => ['uploaded_by', fn () => null],
        'its disk' => ['storage_disk', fn () => 'public'],
        'its key' => ['object_key', fn () => 'evidence/other.jpg'],
        'its name' => ['original_name', fn () => 'other.jpg'],
        'its type' => ['mime_type', fn () => 'image/png'],
        'its size' => ['size_bytes', fn () => 1],
        'its hash' => ['sha256', fn () => str_repeat('c', 64)],
        'its visibility' => ['visibility', fn () => 'public'],
    ]);

    it('has a key of its own', function () {
        // Arrange
        TestRecords::attachment(['object_key' => 'evidence/a.jpg']);

        // Act & Assert
        expect(fn () => TestRecords::attachment(['object_key' => 'evidence/a.jpg']))
            ->toThrow(QueryException::class, 'attachments_object_key_unique');
    });

    it('has a type, a size and a hash', function (string $column) {
        // Arrange
        $row = [$column => null];

        // Act & Assert
        expect(fn () => TestRecords::attachment($row))->toThrow(QueryException::class, 'ck_attachments_stored');
    })->with(['mime_type', 'size_bytes', 'sha256']);

    it('is never public', function () {
        // Arrange
        $row = ['visibility' => 'public'];

        // Act & Assert
        expect(fn () => TestRecords::attachment($row))->toThrow(QueryException::class, 'ck_attachments_visibility');
    });
});

describe('who uploaded a file', function () {
    it('is the current user', function () {
        // Arrange
        $userId = TestRecords::user();
        $buildingId = TestRecords::building();
        setDatabaseContext(['user_id' => $userId]);

        // Act
        $id = TestRecords::attachment(['building_id' => $buildingId]);

        // Assert
        expect(DB::table('attachments')->where('id', $id)->value('uploaded_by'))->toBe($userId);
    });

    it('is nobody else', function () {
        // Arrange
        $row = ['building_id' => TestRecords::building(), 'uploaded_by' => TestRecords::user()];
        setDatabaseContext(['user_id' => TestRecords::user()]);

        // Act & Assert
        expect(fn () => TestRecords::attachment($row))->toThrow(QueryException::class, 'uploaded_by must be the current user');
    });
});

describe('the photo of a reading', function () {
    beforeEach(function () {
        $this->buildingId = TestRecords::building();
        $this->periodId = TestRecords::readingPeriod($this->buildingId, 2);
        $this->photoId = TestRecords::attachment(['building_id' => $this->buildingId]);
        $this->read = fn (?int $photoId = null): int => TestRecords::meterReading($this->periodId, TestRecords::meter($this->buildingId), [
            'reading_taken_at' => '2026-02-28 18:00:00+06', 'evidence_attachment_id' => $photoId,
        ]);
        $this->move = fn (int $id, string $status) => DB::table('meter_readings')->where('id', $id)->update(['status' => $status]);
        $this->putPhoto = fn (int $id, ?int $photoId) => DB::table('meter_readings')->where('id', $id)->update(['evidence_attachment_id' => $photoId]);
    });

    it('is of the same building when the reading is submitted', function () {
        // Arrange
        $photoId = TestRecords::attachment();

        // Act & Assert
        expect(fn () => ($this->read)($photoId))->toThrow(QueryException::class, 'fk_meter_reading_evidence_building');
    });

    it('is of the same building when it is replaced', function () {
        // Arrange
        $id = ($this->read)($this->photoId);
        $photoId = TestRecords::attachment();

        // Act & Assert
        expect(fn () => ($this->putPhoto)($id, $photoId))->toThrow(QueryException::class, 'fk_meter_reading_evidence_building');
    });

    it('is not a file of an organization without a building', function () {
        // Arrange
        $id = ($this->read)();
        $photoId = TestRecords::attachment(['building_id' => null, 'tenant_organization_id' => TestRecords::organization()]);

        // Act & Assert
        expect(fn () => ($this->putPhoto)($id, $photoId))->toThrow(QueryException::class, 'fk_meter_reading_evidence_building');
    });

    it('is added and replaced until the reading is decided', function (string $status) {
        // Arrange
        $id = ($this->read)($this->photoId);
        ($this->move)($id, $status);
        $newPhotoId = TestRecords::attachment(['building_id' => $this->buildingId]);

        // Act
        ($this->putPhoto)($id, $newPhotoId);

        // Assert
        expect(DB::table('meter_readings')->where('id', $id)->value('evidence_attachment_id'))->toBe($newPhotoId);
    })->with(['submitted', 'correction_requested']);

    it('stays once the reading is decided', function (string $status, string $change) {
        // Arrange
        $id = ($this->read)($change === 'added' ? null : $this->photoId);
        ($this->move)($id, $status);
        $photoId = $change === 'taken off' ? null : TestRecords::attachment(['building_id' => $this->buildingId]);

        // Act & Assert
        expect(fn () => ($this->putPhoto)($id, $photoId))
            ->toThrow(QueryException::class, 'evidence_attachment_id can no longer change');
    })->with(['approved', 'rejected'])->with(['added', 'replaced', 'taken off']);

    it('may also prove the reading that corrects it', function () {
        // Arrange
        ($this->read)($this->photoId);

        // Act
        $id = ($this->read)($this->photoId);

        // Assert
        expect(DB::table('meter_readings')->where('id', $id)->value('evidence_attachment_id'))->toBe($this->photoId);
    });
});
