<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Who works with meters, readings and reconciliation (owner decision D83,
 * design V7.52, Phase 7A). "manage" is add, change and delete; meter.* covers
 * a building's meters, their placement on flats and occupancies and their
 * events; reading.submit is a reading's draft, submission and correction;
 * reading_period.manage opens a period and moves it to collecting and review.
 *
 * The transition codes the status rules have named since V7.26 are given to
 * roles now: approving readings and periods to the organization admin and
 * the building manager; revising an approved reading, locking and cancelling
 * a period to the organization admin. The view codes are asked by the
 * application; the database rules that use the others come with 000160.
 */
return new class extends Migration
{
    private const array CODES = [
        'meter.view', 'meter.manage', 'reading.view', 'reading.submit', 'reading_period.manage', 'reconciliation.view',
    ];

    /** Transition codes (V7.26) given to roles here. */
    private const array TRANSITION_CODES = [
        'meter_reading.approve', 'meter_reading.revise', 'reading_period.approve', 'reading_period.lock', 'reading_period.cancel',
        'reconciliation.review',
    ];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            INSERT INTO permissions(code, description) VALUES
              ('meter.view',            'See a building''s meters, where they are placed and what happened to them'),
              ('meter.manage',          'Add, change and delete a building''s meters, place them on flats and record their events'),
              ('reading.view',          'See a building''s reading periods and meter readings'),
              ('reading.submit',        'Enter, submit and correct meter readings'),
              ('reading_period.manage', 'Open a reading period and move it to collecting and review'),
              ('reconciliation.view',   'See how a building''s main meter compares with its sub-meters');

            INSERT INTO role_permissions(role_id, permission_id)
            SELECT r.id, p.id
              FROM (VALUES
                ('platform.super_admin',      ARRAY['meter.view', 'reading.view', 'reconciliation.view']),
                ('organization.admin',        ARRAY['meter.view', 'meter.manage', 'reading.view', 'reading.submit', 'reading_period.manage',
                                                    'reconciliation.view', 'meter_reading.approve', 'meter_reading.revise',
                                                    'reading_period.approve', 'reading_period.lock', 'reading_period.cancel',
                                                    'reconciliation.review']),
                ('organization.vendor_staff', ARRAY['meter.view', 'reading.view', 'reconciliation.view']),
                ('building.manager',          ARRAY['meter.view', 'meter.manage', 'reading.view', 'reading.submit', 'reading_period.manage',
                                                    'reconciliation.view', 'meter_reading.approve', 'reading_period.approve',
                                                    'reconciliation.review']),
                ('building.caretaker',        ARRAY['meter.view', 'reading.view', 'reading.submit'])
              ) AS v(role_code, permission_codes)
              JOIN roles r ON r.code = v.role_code
              JOIN permissions p ON p.code = ANY (v.permission_codes);
            SQL);
    }

    /**
     * The matrix rows are hard-deleted pivots; the lifecycle guard would keep
     * the permission codes taken, so the owner switches it off for them. The
     * transition codes stay in the catalogue, held by no role again.
     */
    public function down(): void
    {
        $codes = "'".implode("', '", self::CODES)."'";
        $granted = "'".implode("', '", [...self::CODES, ...self::TRANSITION_CODES])."'";

        DB::unprepared(<<<SQL
            DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions WHERE code IN ({$granted}));
            ALTER TABLE permissions DISABLE TRIGGER trg_00_lifecycle_guard;
            DELETE FROM permissions WHERE code IN ({$codes});
            ALTER TABLE permissions ENABLE TRIGGER trg_00_lifecycle_guard;
            SQL);
    }
};
