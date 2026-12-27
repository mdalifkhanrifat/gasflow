<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Photos that prove a reading (Phase 7F-1, design V7.57).
 * Measured before (doc/plan/probe-7f.sql): a reading took a photo of another
 * building, an approved one had its photo swapped or taken off, and a stored
 * file had its key, hash, building and visibility rewritten, shared its key
 * with another, came without type, size or hash, and named any uploader.
 *
 * - A file row is written once: what it names never changes. It has a type,
 *   size and hash, a key of its own, and is private.
 * - Who uploaded it is the context user.
 * - A reading's photo belongs to the reading's building, and is added,
 *   replaced or taken off only while the reading is submitted or sent back
 *   (owner, 2026-12-27).
 *
 * Attachments have no permission of their own (ownership papers will use
 * them too): the API checks it, and putting a photo on a reading already
 * needs reading.submit. Left to the API (7F-2): the period being collected.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE attachments
              ADD CONSTRAINT attachments_object_key_unique UNIQUE (object_key),
              ADD CONSTRAINT attachments_id_building_id_unique UNIQUE (id, building_id),
              ADD CONSTRAINT ck_attachments_stored CHECK (mime_type IS NOT NULL AND size_bytes IS NOT NULL AND sha256 IS NOT NULL),
              ADD CONSTRAINT ck_attachments_visibility CHECK (visibility = 'private');

            ALTER TABLE meter_readings
              ADD CONSTRAINT fk_meter_reading_evidence_building
              FOREIGN KEY (evidence_attachment_id, building_id) REFERENCES attachments(id, building_id);

            -- Triggers run by name: the scope is still reported before the freeze.
            ALTER TRIGGER trg_validate_attachment_scope ON attachments RENAME TO trg_attachments_0_scope;
            SQL);

        LifecycleSchema::freezeColumns('attachments',
            ['tenant_organization_id', 'building_id', 'uploaded_by', 'storage_disk', 'object_key', 'original_name', 'mime_type', 'size_bytes', 'sha256', 'visibility'],
            editableStatuses: [], name: 'file');
        LifecycleSchema::actorFromContext('attachments', 'uploaded_by');
        LifecycleSchema::freezeColumns('meter_readings', ['evidence_attachment_id'],
            editableStatuses: ['submitted', 'correction_requested'], name: 'photo');
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_meter_readings_freeze_photo ON meter_readings;
            DROP TRIGGER IF EXISTS trg_attachments_actor_uploaded_by ON attachments;
            DROP TRIGGER IF EXISTS trg_attachments_freeze_file ON attachments;
            ALTER TRIGGER trg_attachments_0_scope ON attachments RENAME TO trg_validate_attachment_scope;
            ALTER TABLE meter_readings DROP CONSTRAINT IF EXISTS fk_meter_reading_evidence_building;
            ALTER TABLE attachments
              DROP CONSTRAINT IF EXISTS ck_attachments_visibility,
              DROP CONSTRAINT IF EXISTS ck_attachments_stored,
              DROP CONSTRAINT IF EXISTS attachments_id_building_id_unique,
              DROP CONSTRAINT IF EXISTS attachments_object_key_unique;
            SQL);
    }
};
