<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * An installation agreement keeps its customer's name as an invoice does
 * (Phase 8E-2, design V7.69): the customer is the building organization's,
 * so row-level security hides the name from the gas vendor that collects the
 * installments. The database fills it in, whatever the writer gives.
 */
return new class extends Migration
{
    private const array TERMS = ['organization_id', 'building_id', 'flat_id', 'customer_id', 'agreement_no', 'principal_amount', 'currency', 'installment_count', 'start_date'];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE installation_agreements ADD COLUMN customer_name_snapshot VARCHAR(190) NOT NULL;

            CREATE OR REPLACE FUNCTION validate_installation_agreement_customer() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE customer RECORD;
            BEGIN
              SELECT tenant_organization_id, full_name INTO customer FROM customers WHERE id = NEW.customer_id;
              -- A missing customer is reported by its foreign key.
              IF NOT FOUND THEN
                NEW.customer_name_snapshot := '';
                RETURN NEW;
              END IF;
              IF NOT organization_can_access_building(customer.tenant_organization_id, NEW.building_id) THEN
                RAISE EXCEPTION 'The customer of installation agreement % belongs to an organization without access to building %',
                  NEW.agreement_no, NEW.building_id;
              END IF;
              NEW.customer_name_snapshot := customer.full_name;
              RETURN NEW;
            END; $$;
            SELECT adopt_integrity_check('validate_installation_agreement_customer()');
            CREATE OR REPLACE TRIGGER trg_installation_agreements_customer
              BEFORE INSERT OR UPDATE OF customer_id, building_id, customer_name_snapshot ON installation_agreements
              FOR EACH ROW EXECUTE FUNCTION validate_installation_agreement_customer();
            SQL);
        LifecycleSchema::freezeColumns('installation_agreements', [...self::TERMS, 'customer_name_snapshot'], editableStatuses: ['draft'], name: 'terms');
    }

    public function down(): void
    {
        LifecycleSchema::freezeColumns('installation_agreements', self::TERMS, editableStatuses: ['draft'], name: 'terms');
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION validate_installation_agreement_customer() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE customer_org BIGINT;
            BEGIN
              SELECT tenant_organization_id INTO customer_org FROM customers WHERE id = NEW.customer_id;
              -- No customer, or a missing one (reported by its foreign key).
              IF customer_org IS NOT NULL AND NOT organization_can_access_building(customer_org, NEW.building_id) THEN
                RAISE EXCEPTION 'The customer of installation agreement % belongs to an organization without access to building %',
                  NEW.agreement_no, NEW.building_id;
              END IF;
              RETURN NEW;
            END; $$;
            SELECT adopt_integrity_check('validate_installation_agreement_customer()');
            CREATE OR REPLACE TRIGGER trg_installation_agreements_customer
              BEFORE INSERT OR UPDATE OF customer_id, building_id ON installation_agreements
              FOR EACH ROW EXECUTE FUNCTION validate_installation_agreement_customer();
            ALTER TABLE installation_agreements DROP COLUMN customer_name_snapshot;
            SQL);
    }
};
