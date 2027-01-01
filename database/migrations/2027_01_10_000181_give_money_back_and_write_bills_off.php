<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Refunds and write-offs (Phase 9D-1, design V7.73; owner, 2027-01-01): the
 * manager asks for a refund of an advance, the admin approves it and writes a
 * bill off.
 *
 * - A refund says who approved it and, once given, how: by bank or wallet with
 *   its reference, not on a day to come. Its number is unique in its payment,
 *   as a vendor cannot see the numbers of the others.
 * - A payment of which money was given back is not reversed.
 * - A bill says when it was written off; what settled it until then stays.
 */
return new class extends Migration
{
    private const array BILL_STATUSES = ['draft', 'approved', 'issued', 'partially_paid', 'paid', 'overdue', 'void'];

    public function up(): void
    {
        Schema::table('refunds', function (Blueprint $table): void {
            $table->string('method', 60)->nullable();
            $table->foreign('method')->references('code')->on('payment_method_catalog');
            $table->foreignId('approved_by')->nullable()->constrained('users');
            $table->timestampTz('approved_at')->nullable();
            $table->dropUnique('refunds_refund_no_unique');
            $table->unique(['payment_id', 'refund_no'], 'uq_refund_no');
        });
        Schema::table('invoices', fn (Blueprint $table) => $table->timestampTz('written_off_at')->nullable());
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION validate_refund_given() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            BEGIN
              -- Without a time ck_refunds_completed reports it.
              IF lifecycle_override_active() OR NEW.status <> 'completed' OR OLD.status = 'completed' OR NEW.processed_at IS NULL THEN
                RETURN NEW;
              END IF;
              IF NEW.method IS NULL THEN
                RAISE EXCEPTION 'Refund % is given by a payment method', NEW.refund_no;
              END IF;
              IF NEW.provider_reference IS NULL AND EXISTS (SELECT 1 FROM payment_method_catalog m WHERE m.code = NEW.method AND m.method_type NOT IN ('cash', 'other')) THEN
                RAISE EXCEPTION 'Refund % by % needs the reference of the transaction', NEW.refund_no, NEW.method;
              END IF;
              IF NEW.processed_at > clock_timestamp() THEN
                RAISE EXCEPTION 'Refund % is given in the future, at %', NEW.refund_no, NEW.processed_at;
              END IF;
              RETURN NEW;
            END; $$;
            SELECT adopt_integrity_check('validate_refund_given()');
            CREATE TRIGGER trg_validate_refund_given BEFORE UPDATE OF status ON refunds FOR EACH ROW EXECUTE FUNCTION validate_refund_given();
            SQL);
        LifecycleSchema::stampWhenStatus('refunds', 'approved_at', ['approved']);
        LifecycleSchema::stampActorWhenStatus('refunds', 'approved_by', ['approved']);
        LifecycleSchema::writeOnce('refunds', ['approved_at', 'approved_by'], 'approval');
        LifecycleSchema::freezeColumns('refunds', ['provider_reference', 'processed_at', 'method'], editableStatuses: ['requested', 'approved', 'processing', 'failed'], name: 'processed');
        LifecycleSchema::requireChildrenStatus('payments', child: 'refunds', foreignKey: 'payment_id',
            whenStatuses: ['reversed'], childStatuses: ['requested', 'approved', 'processing', 'failed', 'rejected']);
        LifecycleSchema::stampWhenStatus('invoices', 'written_off_at', ['written_off']);
        LifecycleSchema::writeOnce('invoices', ['written_off_at'], 'write_off');
        LifecycleSchema::requireParentStatus('payment_allocations', parent: 'invoices', foreignKey: 'invoice_id',
            parentStatuses: self::BILL_STATUSES, whenStatuses: ['reversed'], name: 'written_off');
        LifecycleSchema::requireParentStatus('credit_notes', parent: 'invoices', foreignKey: 'invoice_id',
            parentStatuses: self::BILL_STATUSES, whenStatuses: ['void'], name: 'written_off');
    }

    public function down(): void
    {
        LifecycleSchema::freezeColumns('refunds', ['provider_reference', 'processed_at'], editableStatuses: ['requested', 'approved', 'processing', 'failed'], name: 'processed');
        DB::unprepared(<<<'SQL'
            DROP TRIGGER trg_credit_notes_parent_written_off ON credit_notes;
            DROP TRIGGER trg_payment_allocations_parent_written_off ON payment_allocations;
            DROP TRIGGER trg_invoices_write_once_write_off ON invoices;
            DROP TRIGGER trg_invoices_stamp_written_off_at ON invoices;
            DROP TRIGGER trg_payments_children_refunds ON payments;
            DROP TRIGGER trg_refunds_write_once_approval ON refunds;
            DROP TRIGGER trg_refunds_stamp_approved_at ON refunds;
            DROP TRIGGER trg_refunds_stamp_approved_by ON refunds;
            DROP TRIGGER trg_validate_refund_given ON refunds;
            DROP FUNCTION validate_refund_given();
            SQL);
        Schema::table('invoices', fn (Blueprint $table) => $table->dropColumn('written_off_at'));
        Schema::table('refunds', function (Blueprint $table): void {
            $table->dropUnique('uq_refund_no');
            $table->unique('refund_no');
            $table->dropColumn(['method', 'approved_by', 'approved_at']);
        });
    }
};
