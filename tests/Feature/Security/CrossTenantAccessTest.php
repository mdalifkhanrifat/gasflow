<?php

/**
 * Cross-tenant access through the API (design 01 §12.9, D62): an identifier
 * of another organization's record gets exactly the answer of an unknown one
 * and changes nothing, under row-level security and by the application alone
 * (the test login bypasses the policies), and every API route is on a
 * reviewed list, so a new route cannot arrive without its access being
 * looked at.
 */

use App\Models\User;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Tests\Support\TestRecords;

/**
 * A member (with an organization role) of a new organization, and another
 * organization with a building.
 *
 * @return array{user: User, own: int, other: int, otherBuilding: int}
 */
function tenantPair(): array
{
    $ownId = TestRecords::organization();
    $otherId = TestRecords::organization();
    $user = User::factory()->withTwoFactor()->create();
    TestRecords::membershipRole(TestRecords::membership($ownId, $user->id), 'organization.admin');

    return ['user' => $user, 'own' => $ownId, 'other' => $otherId, 'otherBuilding' => TestRecords::building($otherId)];
}

/**
 * Both layers: the runtime role under row-level security, then the
 * application alone.
 */
dataset('access layers', [
    'under row-level security' => [true],
    'by the application alone' => [false],
]);

function onLayer(bool $rowLevelSecurity): void
{
    if ($rowLevelSecurity) {
        useAppRole();
    }
}

function publicIdIn(string $table, int $id): string
{
    return (string) DB::table($table)->where('id', $id)->value('public_id');
}

/**
 * Every API route and who may call it; a new route is added here once its
 * access has been reviewed (and, when it takes an identifier, tested below).
 */
const REVIEWED_API_ROUTES = [
    'POST api/v1/auth/email/verification-notification' => 'signed-in user, own email only',
    'GET|HEAD api/v1/auth/email/verify/{id}/{hash}' => 'signed link of the signed-in user (EmailVerificationTest)',
    'POST api/v1/auth/forgot-password' => 'guest, same answer for every email',
    'POST api/v1/auth/login' => 'guest',
    'POST api/v1/auth/logout' => 'signed-in user',
    'POST api/v1/auth/reset-password' => 'guest with a reset token',
    'POST api/v1/auth/two-factor-challenge' => 'guest after the password step, own pending sign-in (TwoFactorSignInTest)',
    'POST api/v1/auth/user/confirm-password' => 'signed-in user, own password',
    'GET|HEAD api/v1/auth/user/confirmed-password-status' => 'signed-in user',
    'POST api/v1/auth/user/confirmed-two-factor-authentication' => 'signed-in user, own two-factor, recent password',
    'POST api/v1/auth/user/two-factor-authentication' => 'signed-in user, own two-factor, recent password',
    'DELETE api/v1/auth/user/two-factor-authentication' => 'signed-in user, own two-factor, recent password',
    'GET|HEAD api/v1/auth/user/two-factor-qr-code' => 'signed-in user, own two-factor, recent password',
    'GET|HEAD api/v1/auth/user/two-factor-recovery-codes' => 'signed-in user, own two-factor, recent password',
    'POST api/v1/auth/user/two-factor-recovery-codes' => 'signed-in user, own two-factor, recent password',
    'GET|HEAD api/v1/auth/user/two-factor-secret-key' => 'signed-in user, own two-factor, recent password',
    'PUT api/v1/devices/{deviceUuid}' => 'signed-in user, own devices (DeviceRegistrationTest)',
    'PUT api/v1/devices/{deviceUuid}/push' => 'signed-in user, own devices (DevicePushTest)',
    'DELETE api/v1/devices/{deviceUuid}/push' => 'signed-in user, own devices (DevicePushTest)',
    'GET|HEAD api/v1/push-key' => 'signed-in user, the public key of the installation (DevicePushTest)',
    'GET|HEAD api/v1/invitations/{membership}' => 'signed link of the invited user, read as that user (InvitationsTest)',
    'PUT api/v1/invitations/{membership}' => 'signed link of the invited user; an existing user signed in as themselves (InvitationsTest)',
    'GET|HEAD api/v1/locale' => 'anyone',
    'PUT api/v1/locale' => 'anyone, own session',
    'GET|HEAD api/v1/me' => 'signed-in user, own data',
    'GET|HEAD api/v1/me/devices' => 'signed-in user, own devices (AccountAccessTest)',
    'DELETE api/v1/me/devices/{deviceUuid}' => 'signed-in user, own other devices (AccountAccessTest)',
    'GET|HEAD api/v1/me/sessions' => 'signed-in user, own sessions (AccountAccessTest)',
    'DELETE api/v1/me/sessions/{session}' => 'signed-in user, own other sessions (AccountAccessTest)',
    'PUT api/v1/auth/user/password' => 'signed-in user, own password with the current one (AccountAccessTest)',
    'GET|HEAD api/v1/organizations' => 'signed-in user: organizations they created or are invited to / work in (OrganizationsTest)',
    'POST api/v1/organizations' => 'platform super admin with organization.create (OrganizationsTest)',
    'PUT api/v1/organizations/{organization}' => 'organization.update, the context organization only (below)',
    'GET|HEAD api/v1/platform/organizations' => 'platform.organization_directory, every organization through the directory lookup, no tenant row (OrganizationDirectoryTest)',
    'GET|HEAD api/v1/platform/organizations/{organization}/buildings' => 'platform.organization_directory, one organization\'s buildings through the directory lookup; refused to an organization admin even for its own (OrganizationDirectoryTest)',
    'GET|HEAD api/v1/statuses' => 'anyone, platform catalogue',
    'GET|HEAD api/v1/features' => 'signed-in user, platform feature catalogue (PlanCatalogueApiTest)',
    'GET|HEAD api/v1/platform/subscriptions' => 'platform.subscription.view, every subscription with its building and owner named by the subscription buildings lookup, no other tenant row (SubscriptionApiTest)',
    'POST api/v1/platform/subscriptions' => 'platform.subscription.manage, a building named by the subscription buildings lookup (SubscriptionWriteApiTest)',
    'PUT api/v1/platform/subscriptions/{subscription}/status' => 'platform.subscription.manage, a subscription the platform reads (SubscriptionWriteApiTest)',
    'PUT api/v1/platform/subscriptions/{subscription}/renewal' => 'platform.subscription.manage, a subscription the platform reads (SubscriptionWriteApiTest)',
    'POST api/v1/platform/subscriptions/{subscription}/plan-change' => 'platform.subscription.manage, a subscription the platform reads (SubscriptionWriteApiTest)',
    'GET|HEAD api/v1/platform/saas-invoices' => 'platform.subscription.view, every SaaS invoice with its building and owner named by the subscription buildings lookup, no other tenant row (SaasInvoiceApiTest)',
    'GET|HEAD api/v1/platform/saas-invoices/{invoice}' => 'platform.subscription.view, an invoice the platform reads, else 404 (SaasInvoiceApiTest)',
    'POST api/v1/platform/saas-invoices' => 'platform.subscription.manage, a subscription the platform reads (SaasInvoiceWriteApiTest)',
    'PUT api/v1/platform/saas-invoices/{invoice}/status' => 'platform.subscription.manage, an invoice the platform reads (SaasInvoiceWriteApiTest)',
    'POST api/v1/platform/saas-invoices/{invoice}/payments' => 'platform.subscription.manage, an invoice the platform reads (SaasInvoiceWriteApiTest)',
    'PUT api/v1/platform/saas-invoices/{invoice}/payments/{payment}/status' => 'platform.subscription.manage, a payment of that invoice (SaasInvoiceWriteApiTest)',
    'GET|HEAD api/v1/payment-methods' => 'signed-in user, the platform payment method catalogue, no tenant data (SaasInvoiceWriteApiTest)',
    'GET|HEAD api/v1/meter-types' => 'signed-in user, the platform meter type catalogue (switched-off types only for platform.catalogue.manage), no tenant data (MeterTypeApiTest)',
    'POST api/v1/meter-types' => 'platform.catalogue.manage, a platform catalogue without tenant data (MeterTypeApiTest)',
    'PUT api/v1/meter-types/{meterType}' => 'platform.catalogue.manage, a platform catalogue without tenant data (MeterTypeApiTest)',
    'PUT api/v1/meter-types/{meterType}/status' => 'platform.catalogue.manage, a platform catalogue without tenant data; main stays active (MeterTypeApiTest)',
    'GET|HEAD api/v1/saas-invoices' => 'subscription.view, SaaS invoices of the context organization\'s own buildings, not granted ones (SaasInvoiceApiTest)',
    'GET|HEAD api/v1/saas-invoices/{invoice}' => 'subscription.view, an invoice of an own building, else 404 (SaasInvoiceApiTest)',
    'GET|HEAD api/v1/subscriptions' => 'subscription.view, subscriptions of the context organization\'s own buildings, not granted ones (SubscriptionApiTest)',
    'GET|HEAD api/v1/plans' => 'signed-in user: offered and retired plans; drafts and templates with platform.catalogue.manage, subscriber counts with platform.subscription.view (PlanCatalogueApiTest)',
    'GET|HEAD api/v1/plans/{plan}' => 'signed-in user, one plan by code; a draft is not found without platform.catalogue.manage (PlanCatalogueApiTest)',
    'POST api/v1/plans' => 'platform.catalogue.manage, a platform catalogue without tenant rows (PlanWriteApiTest)',
    'PUT api/v1/plans/{plan}' => 'platform.catalogue.manage, a platform catalogue without tenant rows (PlanWriteApiTest)',
    'PUT api/v1/plans/{plan}/status' => 'platform.catalogue.manage, a platform catalogue without tenant rows (PlanWriteApiTest)',
    'PUT api/v1/plans/{plan}/templates' => 'platform.catalogue.manage, a platform catalogue without tenant rows (PlanWriteApiTest)',
    'POST api/v1/plans/{plan}/versions' => 'platform.catalogue.manage, a platform catalogue without tenant rows (PlanVersionApiTest)',
    'PUT api/v1/plans/{plan}/versions/{version}' => 'platform.catalogue.manage, drafts of that plan only (PlanVersionApiTest)',
    'DELETE api/v1/plans/{plan}/versions/{version}' => 'platform.catalogue.manage, drafts of that plan only (PlanVersionApiTest)',
    'PUT api/v1/plans/{plan}/versions/{version}/status' => 'platform.catalogue.manage, versions of that plan only (PlanVersionApiTest)',
    'POST api/v1/users/{user}/two-factor-reset' => 'platform super admin with platform.two_factor_reset, recent password, users they created or members of the switched organization (TwoFactorResetTest, below)',
    'GET|HEAD api/v1/recycle-bin' => 'recycle_bin.view, hidden rows counted under row-level security; platform tables only with platform.catalogue.manage (RecycleBinApiTest)',
    'GET|HEAD api/v1/recycle-bin/{entity}' => 'recycle_bin.view, hidden rows under row-level security; a platform table or one outside the bin is 404 (RecycleBinApiTest)',
    'POST api/v1/recycle-bin/{entity}/{recordKey}/restore' => 'recycle_bin.restore, a row the caller sees, else 404; each table\'s own database rules still apply (RecycleBinApiTest)',
    'GET|HEAD api/v1/history/{type}/{record}' => 'whoever may read the record (its policy\'s view), else 404; trail entries under row-level security, device and place with audit.view (RecordHistoryApiTest, below)',
    'GET|HEAD api/v1/buildings' => 'building.view, buildings the context organization owns or is granted, only where the user holds it (BuildingApiTest)',
    'GET|HEAD api/v1/buildings/{building}' => 'building.view in that building of the context organization (BuildingApiTest)',
    'POST api/v1/buildings' => 'building.create, a building of the context organization itself (BuildingWriteApiTest)',
    'PUT api/v1/buildings/{building}' => 'building.update, buildings the context organization owns, not granted ones (BuildingWriteApiTest)',
    'DELETE api/v1/buildings/{building}' => 'building.update, buildings the context organization owns, not granted ones (BuildingWriteApiTest)',
    'PUT api/v1/buildings/{building}/status' => 'building.update, buildings the context organization owns, not granted ones (BuildingWriteApiTest)',
    'GET|HEAD api/v1/buildings/{building}/flats' => 'flat.view in that building, owned or granted (FlatApiTest)',
    'POST api/v1/buildings/{building}/flats' => 'flat.manage in that building, owned or under a building_manager grant (FlatApiTest)',
    'PUT api/v1/buildings/{building}/flats/{flat}' => 'flat.manage in that building, owned or under a building_manager grant (FlatApiTest)',
    'DELETE api/v1/buildings/{building}/flats/{flat}' => 'flat.manage in that building, owned or under a building_manager grant (FlatApiTest)',
    'PUT api/v1/buildings/{building}/flats/{flat}/status' => 'flat.manage in that building, owned or under a building_manager grant (FlatApiTest)',
    'GET|HEAD api/v1/buildings/{building}/flats/{flat}/occupancies' => 'occupancy.view in that building, owned or granted; a live flat of it (OccupancyApiTest)',
    'POST api/v1/buildings/{building}/flats/{flat}/occupancies' => 'occupancy.manage where flats are written, own customers only (OccupancyApiTest)',
    'PUT api/v1/buildings/{building}/flats/{flat}/occupancies/{occupancy}/status' => 'occupancy.manage where flats are written (OccupancyApiTest)',
    'GET|HEAD api/v1/buildings/{building}/meters' => 'meter.view in that building, owned or granted (MeterApiTest)',
    'POST api/v1/buildings/{building}/meters' => 'meter.manage in that building, owned or under a building_manager grant (MeterApiTest)',
    'PUT api/v1/buildings/{building}/meters/{meter}' => 'meter.manage in that building, owned or under a building_manager grant (MeterApiTest)',
    'DELETE api/v1/buildings/{building}/meters/{meter}' => 'meter.manage in that building, owned or under a building_manager grant (MeterApiTest)',
    'PUT api/v1/buildings/{building}/meters/{meter}/status' => 'meter.manage in that building, owned or under a building_manager grant (MeterApiTest)',
    'GET|HEAD api/v1/buildings/{building}/meters/{meter}/history' => 'meter.view in that building, owned or granted; a live meter of it (MeterPlacementApiTest)',
    'POST api/v1/buildings/{building}/meters/{meter}/assignments' => 'meter.manage where meters are written; a live flat of the same building (MeterPlacementApiTest)',
    'PUT api/v1/buildings/{building}/meters/{meter}/assignments/{assignment}/end' => 'meter.manage where meters are written; a live meter of it (MeterPlacementApiTest)',
    'GET|HEAD api/v1/buildings/{building}/meters/{meter}/handovers' => 'meter.view and occupancy.view in that building, owned or granted; a live meter of it (MeterHandoverApiTest)',
    'POST api/v1/buildings/{building}/meters/{meter}/handovers' => 'meter.manage where meters are written; an occupancy of the flat the meter is in (MeterHandoverApiTest)',
    'PUT api/v1/buildings/{building}/meters/{meter}/handovers/{handover}/cancellation' => 'meter.manage where meters are written; a handover of that meter (MeterHandoverApiTest)',
    'PUT api/v1/buildings/{building}/meters/{meter}/removal' => 'meter.manage where meters are written; a live meter of it (MeterPlacementApiTest)',
    'POST api/v1/buildings/{building}/meters/{meter}/replacement' => 'meter.manage where meters are written; a live meter of it (MeterPlacementApiTest)',
    'GET|HEAD api/v1/buildings/{building}/supply-changes' => 'gas_supply.view in that building, owned or granted (SupplyChangeApiTest)',
    'POST api/v1/buildings/{building}/supply-changes' => 'gas_supply.record in an own building; another vendor with ownership.manage and building_access.grant (SupplyChangeApiTest)',
    'PUT api/v1/buildings/{building}/supply-changes/{change}/status' => 'gas_supply.record and supply_change.verify in an own building; a change of that building (SupplyChangeApiTest)',
    'GET|HEAD api/v1/buildings/{building}/gas-supply-receipts' => 'gas_supply.view in that building, owned or granted; receipts of the context organization only (SupplyReceiptApiTest)',
    'POST api/v1/buildings/{building}/gas-supply-receipts' => 'gas_supply.record in a building the organization is or was the gas vendor of (SupplyReceiptApiTest)',
    'PUT api/v1/buildings/{building}/gas-supply-receipts/{receipt}' => 'gas_supply.record where receipts are written; a receipt of the context organization there (SupplyReceiptApiTest)',
    'PUT api/v1/buildings/{building}/gas-supply-receipts/{receipt}/status' => 'gas_supply.record and the permission of the move, where receipts are written; a receipt of the context organization there (SupplyReceiptApiTest)',
    'GET|HEAD api/v1/buildings/{building}/tariffs' => 'tariff.view in that building, by its owner or a vendor of it, which finds its own rates only (TariffApiTest)',
    'POST api/v1/buildings/{building}/tariffs' => 'tariff.manage in a building the organization is the gas vendor of (TariffApiTest)',
    'PUT api/v1/buildings/{building}/tariffs/{tariff}' => 'tariff.manage where rates are written; a rate of the context organization there (TariffApiTest)',
    'PUT api/v1/buildings/{building}/tariffs/{tariff}/status' => 'tariff.manage and the permission of the move, where rates are written; a rate of the context organization there (TariffApiTest)',
    'GET|HEAD api/v1/buildings/{building}/charge-rules' => 'tariff.view in that building, by its owner or a vendor of it, which finds its own charges only (ChargeRuleApiTest)',
    'POST api/v1/buildings/{building}/charge-rules' => 'tariff.manage in a building the organization is the gas vendor of (ChargeRuleApiTest)',
    'PUT api/v1/buildings/{building}/charge-rules/{charge}' => 'tariff.manage where charges are written; a charge of the context organization there (ChargeRuleApiTest)',
    'PUT api/v1/buildings/{building}/charge-rules/{charge}/status' => 'tariff.manage and the permission of the move, where charges are written; a charge of the context organization there (ChargeRuleApiTest)',
    'PUT api/v1/buildings/{building}/charge-rules/{charge}/last-day' => 'tariff.approve where charges are written; a charge of the context organization there (ChargeRuleApiTest)',
    'GET|HEAD api/v1/buildings/{building}/billing-settings' => 'tariff.view in that building, by its owner or a vendor of it (BillingSettingApiTest)',
    'POST api/v1/buildings/{building}/billing-settings' => 'tariff.approve in a building the organization is the gas vendor of (BillingSettingApiTest)',
    'DELETE api/v1/buildings/{building}/billing-settings/{setting}' => 'tariff.approve where the schedule is written; a setting of that building (BillingSettingApiTest)',
    'GET|HEAD api/v1/buildings/{building}/billing-cycles' => 'billing.view in that building, by its owner or a vendor of it, which counts its own invoices only (BillingCycleApiTest)',
    'POST api/v1/buildings/{building}/billing-cycles' => 'billing.manage in a building the organization is or was the gas vendor of; a reading period of it (BillingCycleApiTest)',
    'GET|HEAD api/v1/buildings/{building}/billing-cycles/{cycle}' => 'billing.view in that building; a cycle of it (BillingCycleApiTest)',
    'PUT api/v1/buildings/{building}/billing-cycles/{cycle}/calculation' => 'billing.manage where bills are written; a cycle of it (BillingCycleApiTest)',
    'PUT api/v1/buildings/{building}/billing-cycles/{cycle}/status' => 'billing.manage and the permission of the move, where bills are written; a cycle of it and the own invoices (BillStepsApiTest)',
    'PUT api/v1/buildings/{building}/invoices/{invoice}/status' => 'billing.manage and invoice.void, by the vendor that billed it (BillStepsApiTest)',
    'GET|HEAD api/v1/buildings/{building}/billing-cycles/{cycle}/invoices' => 'billing.view in that building, by its owner or a vendor of it, which finds its own invoices only (BillingCycleApiTest)',
    'GET|HEAD api/v1/buildings/{building}/credit-notes' => 'billing.view in that building, by its owner or a vendor of it, which finds those on its own invoices only (BillCorrectionApiTest)',
    'POST api/v1/buildings/{building}/invoices/{invoice}/credit-notes' => 'billing.manage, by the vendor that billed it (BillCorrectionApiTest)',
    'PUT api/v1/buildings/{building}/credit-notes/{note}/status' => 'billing.manage and the permission of the move, on an own invoice (BillCorrectionApiTest)',
    'POST api/v1/buildings/{building}/payments/{payment}/allocations' => 'payment.record, an own payment of that building (RefundApiTest)',
    'POST api/v1/buildings/{building}/payments/{payment}/refunds' => 'payment.record, an own payment of that building (RefundApiTest)',
    'GET|HEAD api/v1/buildings/{building}/refunds' => 'billing.view in that building, by its owner or a vendor of it, which finds its own only (RefundApiTest)',
    'PUT api/v1/buildings/{building}/refunds/{refund}/status' => 'payment.record and payment.refund, of an own payment of that building (RefundApiTest)',
    'GET|HEAD api/v1/buildings/{building}/customers/{customer}/account' => 'billing.view in that building, by its owner or a vendor of it, which finds what it billed only (CustomerAccountApiTest)',
    'GET|HEAD api/v1/buildings/{building}/payments' => 'billing.view in that building, by its owner or a vendor of it, which finds its own only (PaymentApiTest)',
    'POST api/v1/buildings/{building}/payments' => 'payment.record, by the vendor that billed the customer (PaymentApiTest)',
    'GET|HEAD api/v1/buildings/{building}/payments/{payment}' => 'billing.view in that building; one of those it lists (PaymentApiTest)',
    'PUT api/v1/buildings/{building}/payments/{payment}/status' => 'payment.record and payment.reverse, an own one of that building (PaymentApiTest)',
    'GET|HEAD api/v1/buildings/{building}/installation-agreements' => 'billing.view in that building, by its owner or a vendor of it, which finds its own only (InstallationAgreementApiTest)',
    'POST api/v1/buildings/{building}/installation-agreements' => 'billing.manage, by a vendor that still supplies it (InstallationAgreementApiTest)',
    'GET|HEAD api/v1/buildings/{building}/installation-agreements/{agreement}' => 'billing.view in that building; one of those it lists (InstallationAgreementApiTest)',
    'PUT api/v1/buildings/{building}/installation-agreements/{agreement}' => 'billing.manage, an own draft of that building (InstallationAgreementApiTest)',
    'PUT api/v1/buildings/{building}/installation-agreements/{agreement}/status' => 'billing.manage and the permission of the move, an own one of that building (InstallationAgreementApiTest)',
    'PUT api/v1/buildings/{building}/installation-agreements/{agreement}/installments/{installment}/status' => 'billing.manage and installation.waive, a part of an own one (InstallationAgreementApiTest)',
    'GET|HEAD api/v1/buildings/{building}/price-differences' => 'billing.view in that building, by its owner or a vendor of it, which finds those of its own invoices only (PriceDifferenceApiTest)',
    'PUT api/v1/buildings/{building}/price-differences' => 'billing.manage and tariff.retro, on own invoices (PriceDifferenceApiTest)',
    'PUT api/v1/buildings/{building}/price-differences/{difference}/status' => 'billing.manage and tariff.retro, on an own invoice (PriceDifferenceApiTest)',
    'GET|HEAD api/v1/buildings/{building}/tariffs/{tariff}/price-differences' => 'tariff.manage and tariff.approve, an own rate of that building (PriceDifferenceApiTest)',
    'GET|HEAD api/v1/buildings/{building}/billing-disputes' => 'billing.view in that building, by its owner or a vendor of it, which finds those on its own invoices only (BillCorrectionApiTest)',
    'POST api/v1/buildings/{building}/invoices/{invoice}/disputes' => 'billing.manage, by the vendor that billed it (BillCorrectionApiTest)',
    'GET|HEAD api/v1/buildings/{building}/customer-messages' => 'billing.view in that building; only what the context organization sent (CustomerMessageTest)',
    'POST api/v1/guest/bills' => 'whoever knows the meter and the mobile number, that customer only (CustomerBillsTest)',
    'GET|HEAD api/v1/guest/invoice' => 'whoever has the link, its one bill only (GuestLinkApiTest)',
    'GET|HEAD api/v1/buildings/{building}/invoices/{invoice}/link' => 'billing.manage on a plan with guest links, by the vendor that billed it (GuestLinkApiTest)',
    'POST api/v1/buildings/{building}/invoices/{invoice}/link' => 'billing.manage on a plan with guest links, by the vendor that billed it (GuestLinkApiTest)',
    'DELETE api/v1/buildings/{building}/invoices/{invoice}/link' => 'billing.manage on a plan with guest links, by the vendor that billed it (GuestLinkApiTest)',
    'PUT api/v1/buildings/{building}/billing-disputes/{dispute}/status' => 'billing.manage, on an own invoice (BillCorrectionApiTest)',
    'GET|HEAD api/v1/buildings/{building}/invoices' => 'billing.view in that building, by its owner or a vendor of it, which finds its own invoices only (BillingCycleApiTest)',
    'GET|HEAD api/v1/buildings/{building}/invoices/{invoice}' => 'billing.view in that building, by its owner or the vendor that billed it (BillingCycleApiTest)',
    'GET|HEAD api/v1/buildings/{building}/reading-periods/{period}/bill-preview' => 'billing.manage where bills are written; a period of it (BillPreviewTest)',
    'GET|HEAD api/v1/buildings/{building}/reading-periods' => 'reading.view in that building, owned or granted (ReadingPeriodApiTest)',
    'POST api/v1/buildings/{building}/reading-periods' => 'reading_period.manage in that building, owned or under a building_manager grant (ReadingPeriodApiTest)',
    'GET|HEAD api/v1/buildings/{building}/reading-periods/{period}' => 'reading.view in that building, owned or granted; a period of it (ReadingPeriodApiTest)',
    'GET|HEAD api/v1/buildings/{building}/reading-periods/{period}/meters' => 'reading.view in that building, owned or granted; a period of it (ReadingPeriodApiTest)',
    'PUT api/v1/buildings/{building}/reading-periods/{period}/status' => 'reading_period.manage and the permission of the move, where periods are written; a period of it (ReadingPeriodApiTest)',
    'GET|HEAD api/v1/buildings/{building}/reading-periods/{period}/reconciliation' => 'reconciliation.view in that building, owned or granted; a period of it (ReconciliationApiTest)',
    'POST api/v1/buildings/{building}/reading-periods/{period}/reconciliation' => 'reconciliation.review in that building, owned or under a building_manager grant; a period of it (ReconciliationApiTest)',
    'PUT api/v1/buildings/{building}/reading-periods/{period}/reconciliation/decision' => 'reconciliation.review where reconciliations are made; a period of it (ReconciliationApiTest)',
    'POST api/v1/buildings/{building}/reading-periods/{period}/readings' => 'reading.submit in that building, owned or under a building_manager or meter_reader grant; a live meter of it (MeterReadingApiTest)',
    'GET|HEAD api/v1/buildings/{building}/reading-periods/{period}/readings/{reading}' => 'reading.view in that building, owned or granted; a reading of that period (MeterReadingApiTest)',
    'PUT api/v1/buildings/{building}/reading-periods/{period}/readings/{reading}' => 'reading.submit where readings are submitted; a reading of that period (MeterReadingApiTest)',
    'PUT api/v1/buildings/{building}/reading-periods/{period}/readings/{reading}/decision' => 'meter_reading.approve where periods are written; a reading of that period (MeterReadingApiTest)',
    'POST api/v1/buildings/{building}/reading-periods/{period}/readings/{reading}/correction' => 'meter_reading.revise where periods are written; a reading of that period (MeterReadingApiTest)',
    'GET|HEAD api/v1/buildings/{building}/reading-periods/{period}/readings/{reading}/photo' => 'reading.view in that building, owned or granted; the photo of a reading of that period (MeterReadingApiTest)',
    'POST api/v1/buildings/{building}/reading-periods/{period}/readings/{reading}/photo' => 'reading.submit where readings are submitted; a reading of that period (MeterReadingApiTest)',
    'GET|HEAD api/v1/buildings/{building}/ownerships' => 'ownership.view in that building, owned or granted (OwnershipApiTest)',
    'POST api/v1/buildings/{building}/ownerships' => 'ownership.manage in a building the organization owns (OwnershipApiTest)',
    'PUT api/v1/buildings/{building}/ownerships/{ownership}' => 'ownership.manage in a building the organization owns (OwnershipApiTest)',
    'PUT api/v1/buildings/{building}/ownerships/{ownership}/end' => 'ownership.manage in a building the organization owns (OwnershipApiTest)',
    'GET|HEAD api/v1/gas-vendors' => 'ownership.manage; names and public ids of gas vendors only (VendorAssignmentApiTest)',
    'GET|HEAD api/v1/buildings/{building}/vendor-assignments' => 'ownership.view in that building, owned or granted (VendorAssignmentApiTest)',
    'POST api/v1/buildings/{building}/vendor-assignments' => 'ownership.manage in a building the organization owns (VendorAssignmentApiTest)',
    'PUT api/v1/buildings/{building}/vendor-assignments/{assignment}/status' => 'ownership.manage in a building the organization owns (VendorAssignmentApiTest)',
    'GET|HEAD api/v1/buildings/{building}/pipeline-zones' => 'setup.view in that building, owned or granted (PipelineZoneApiTest)',
    'POST api/v1/buildings/{building}/pipeline-zones' => 'setup.manage where flats are written, with module.system_setup in its plan (PipelineZoneApiTest)',
    'PUT api/v1/buildings/{building}/pipeline-zones/{zone}' => 'setup.manage where flats are written, with module.system_setup; a live zone of it (PipelineZoneApiTest)',
    'DELETE api/v1/buildings/{building}/pipeline-zones/{zone}' => 'setup.manage where flats are written, with module.system_setup; a live zone of it (PipelineZoneApiTest)',
    'GET|HEAD api/v1/buildings/{building}/setup-tasks' => 'setup.view in that building, owned or granted (SetupTaskApiTest)',
    'POST api/v1/buildings/{building}/setup-tasks' => 'setup.manage where flats are written, with module.system_setup; own organization\'s assignee (SetupTaskApiTest)',
    'PUT api/v1/buildings/{building}/setup-tasks/{task}' => 'setup.manage where flats are written, with module.system_setup; a live task of it (SetupTaskApiTest)',
    'PUT api/v1/buildings/{building}/setup-tasks/{task}/status' => 'setup.manage where flats are written, with module.system_setup; a live task of it (SetupTaskApiTest)',
    'GET|HEAD api/v1/buildings/{building}/setup-assignees' => 'setup.manage where flats are written; the context organization\'s own members only (SetupTaskApiTest)',
    'GET|HEAD api/v1/customers' => 'customer.view in the context organization or any of its buildings, its own customers (CustomerApiTest)',
    'POST api/v1/customers' => 'customer.manage there, a customer of the context organization (CustomerApiTest)',
    'PUT api/v1/customers/{customer}' => 'customer.manage there, customers of the context organization (CustomerApiTest)',
    'DELETE api/v1/customers/{customer}' => 'customer.manage there, customers of the context organization (CustomerApiTest)',
    'PUT api/v1/customers/{customer}/status' => 'customer.manage there, customers of the context organization (CustomerApiTest)',
    'GET|HEAD api/v1/tenancy/buildings' => 'signed-in user, buildings of the context organization they may work in (BuildingContextTest)',
    'PUT api/v1/tenancy/building' => 'signed-in user, buildings of the context organization they work in (below)',
    'GET|HEAD api/v1/tenancy/context' => 'signed-in user, own context',
    'GET|HEAD api/v1/roles' => 'role.view, the catalogue (MembershipsTest); building roles also with building_membership.assign (BuildingMembershipsTest)',
    'GET|HEAD api/v1/tenancy/active-sessions' => 'membership.view, open sessions of the context organization (ActiveUsersTest)',
    'GET|HEAD api/v1/tenancy/active-session-counts' => 'membership.view, figures of the context organization (ActiveUsersTest)',
    'GET|HEAD api/v1/tenancy/memberships' => 'membership.view, members of the context organization (MembershipsTest)',
    'PUT api/v1/tenancy/memberships/{membership}' => 'membership.update, memberships of the context organization, not one\'s own (below)',
    'PUT api/v1/tenancy/memberships/{membership}/roles' => 'membership.assign_role, memberships of the context organization, not one\'s own (below)',
    'POST api/v1/tenancy/memberships' => 'membership.invite in the context organization (InvitationsTest)',
    'POST api/v1/tenancy/memberships/{membership}/invitation' => 'membership.invite, invited memberships of the context organization (below)',
    'GET|HEAD api/v1/tenancy/access-grants' => 'building_access.view, grants the context organization gave or received (AccessGrantsTest)',
    'POST api/v1/tenancy/access-grants' => 'building_access.grant, buildings the context organization owns (AccessGrantsTest, below)',
    'PUT api/v1/tenancy/access-grants/{grant}' => 'building_access.revoke, grants of buildings the context organization owns (below)',
    'GET|HEAD api/v1/tenancy/placement-candidates' => 'building_membership.assign in the context, the context organization\'s active members by name and email (BuildingMembershipsTest)',
    'GET|HEAD api/v1/tenancy/building-memberships' => 'building_membership.view, the context organization\'s own people, in the chosen building (BuildingMembershipsTest)',
    'POST api/v1/tenancy/building-memberships' => 'building_membership.assign in that building, own active members, buildings the context organization may access (below)',
    'PUT api/v1/tenancy/building-memberships/{buildingMembership}' => 'building_membership.assign in its building, own people only (below)',
    'DELETE api/v1/tenancy/building-memberships/{buildingMembership}' => 'building_membership.assign in its building, own people only (below)',
    'GET|HEAD api/v1/ledger/trial-balance' => 'ledger.close, the books of the context organization only, no identifier taken (LedgerApiTest)',
    'GET|HEAD api/v1/ledger/accounts/{account}/entries' => 'ledger.close, a ready-made account by name in the books of the context organization only (LedgerApiTest)',
    'POST api/v1/ledger/closings' => 'ledger.close, the context organization only, no identifier taken (LedgerApiTest)',
    'GET|HEAD api/v1/dashboard' => 'the context organization only, each part by its permission per building, no identifier taken (DashboardTest)',
    'GET|HEAD api/v1/platform/license' => 'platform.license.manage, the installation itself (LicensePageTest)',
    'PUT api/v1/platform/license' => 'platform.license.manage, the installation itself (LicensePageTest)',
    'GET|HEAD api/v1/history' => 'audit.view, the trail of the context organization only (OrganizationHistoryTest)',
    'GET|HEAD api/v1/reports/cash-book' => 'billing.view in any building, the ledger of the context organization only, another building is a 404 (MoneyReportsTest)',
    'GET|HEAD api/v1/reports/arrears' => 'billing.view in any building, bills of the context organization only, another building is a 404 (MoneyReportsTest)',
    'GET|HEAD api/v1/tenancy/settings' => 'organization.view, defaults of the context organization and the security rules (OrganizationSettingsTest)',
    'PUT api/v1/tenancy/settings' => 'organization.update, the context organization only, no identifier taken (OrganizationSettingsTest)',
    'GET|HEAD api/v1/tenancy/message-texts' => 'organization.view, texts of the context organization, no identifier taken (MessageTextTest)',
    'PUT api/v1/tenancy/message-texts/{event}/{channel}/{locale}' => 'organization.update, the context organization only (MessageTextTest)',
    'DELETE api/v1/tenancy/message-texts/{event}/{channel}/{locale}' => 'organization.update, the context organization only (MessageTextTest)',
    'GET|HEAD api/v1/tenancy/payment-gateways' => 'payment_gateway.manage, accounts of the context organization without secrets, no identifier taken (PaymentGatewayTest)',
    'PUT api/v1/tenancy/payment-gateways/{provider}' => 'payment_gateway.manage, the context organization only (PaymentGatewayTest)',
    'PUT api/v1/tenancy/organization' => 'signed-in user, own memberships (below)',
    'PUT api/v1/tenancy/platform-switch' => 'platform staff with platform.organization_switch (below)',
    'DELETE api/v1/tenancy/platform-switch' => 'signed-in user, own switch',
];

describe('the API routes', function () {
    it('are all reviewed for access', function () {
        // Arrange
        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_starts_with($route->uri(), 'api/'))
            ->map(fn ($route) => implode('|', $route->methods()).' '.$route->uri())
            ->sort()->values()->all();

        // Act
        $reviewed = array_keys(REVIEWED_API_ROUTES);
        sort($reviewed);

        // Assert
        expect($routes)->toBe($reviewed);
    });
});

describe('an identifier of another organization', function () {
    it('gets the answer of an unknown organization when chosen', function (bool $rowLevelSecurity) {
        // Arrange
        $pair = tenantPair();
        $foreign = publicIdIn('organizations', $pair['other']);
        onLayer($rowLevelSecurity);

        // Act
        $answers = array_map(
            fn (string $id) => $this->actingAs($pair['user'])->putJson('/api/v1/tenancy/organization', ['organization' => $id])->json(),
            [$foreign, str_repeat('0', 26)],
        );

        // Assert
        expect($answers[0])->toBe($answers[1])->and($answers[0]['errors'])->toHaveKey('organization');
    })->with('access layers');

    it('gets the answer of an unknown building when chosen', function (bool $rowLevelSecurity) {
        // Arrange
        $pair = tenantPair();
        $foreign = publicIdIn('buildings', $pair['otherBuilding']);
        onLayer($rowLevelSecurity);

        // Act
        $answers = array_map(
            fn (string $id) => $this->actingAs($pair['user'])->putJson('/api/v1/tenancy/building', ['building' => $id])->json(),
            [$foreign, str_repeat('0', 26)],
        );

        // Assert
        expect($answers[0])->toBe($answers[1])->and($answers[0]['errors'])->toHaveKey('building');
    })->with('access layers');

    it('changes nothing when chosen', function (bool $rowLevelSecurity) {
        // Arrange
        $pair = tenantPair();
        $this->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $pair['own'], 'building_id' => null]]);
        $foreignOrganization = publicIdIn('organizations', $pair['other']);
        $foreignBuilding = publicIdIn('buildings', $pair['otherBuilding']);
        onLayer($rowLevelSecurity);

        // Act
        $this->actingAs($pair['user'])->putJson('/api/v1/tenancy/organization', ['organization' => $foreignOrganization]);
        $this->actingAs($pair['user'])->putJson('/api/v1/tenancy/building', ['building' => $foreignBuilding]);

        // Assert
        expect([session(TenantChoice::SESSION_KEY.'.organization_id'), session(TenantChoice::SESSION_KEY.'.building_id')])
            ->toBe([$pair['own'], null]);
    })->with('access layers');

    it('gets the answer of an unknown organization when a member tries the staff switch', function (bool $rowLevelSecurity) {
        // Arrange
        $pair = tenantPair();
        $foreign = publicIdIn('organizations', $pair['other']);
        onLayer($rowLevelSecurity);

        // Act
        $answers = array_map(
            fn (string $id) => $this->actingAs($pair['user'])->putJson('/api/v1/tenancy/platform-switch', ['organization' => $id])->json(),
            [$foreign, str_repeat('0', 26)],
        );

        // Assert
        expect($answers[0])->toBe($answers[1])->and($answers[0]['errors'])->toHaveKey('organization');
    })->with('access layers');

    it('is ignored when forged into the session', function (bool $rowLevelSecurity) {
        // Arrange
        $pair = tenantPair();
        $this->withSession([TenantChoice::SESSION_KEY => [
            'organization_id' => $pair['other'], 'building_id' => $pair['otherBuilding'], 'switched_into' => null,
        ]]);
        $own = publicIdIn('organizations', $pair['own']);
        onLayer($rowLevelSecurity);

        // Act
        $context = $this->actingAs($pair['user'])->getJson('/api/v1/tenancy/context')->json('data');

        // Assert
        expect([$context['organization']['id'], $context['building'], $context['platform_switch']])->toBe([$own, null, false]);
    })->with('access layers');

    it('gets the answer of an unknown user when a two-factor reset names its member', function (bool $rowLevelSecurity) {
        // Arrange
        $pair = tenantPair();
        $super = User::factory()->withTwoFactor()->create();
        DB::table('platform_user_roles')->insert(['user_id' => $super->id, 'role_id' => TestRecords::roleId('platform.super_admin')]);
        $foreign = User::factory()->withTwoFactor()->create();
        TestRecords::membership($pair['other'], $foreign->id);
        $this->withSession([
            TenantChoice::SESSION_KEY => ['organization_id' => $pair['own'], 'building_id' => null, 'switched_into' => publicIdIn('organizations', $pair['own'])],
            'auth.password_confirmed_at' => time(),
        ]);
        onLayer($rowLevelSecurity);

        // Act
        $answers = array_map(
            fn (string $id) => $this->actingAs($super)->postJson("/api/v1/users/{$id}/two-factor-reset", ['reason' => 'Lost every second factor'])
                ->assertNotFound()->json(),
            [$foreign->public_id, str_repeat('0', 26)],
        );

        // Assert
        DB::statement('RESET ROLE');
        expect($answers[0])->toBe($answers[1])
            ->and(DB::table('users')->where('id', $foreign->id)->value('two_factor_confirmed_at'))->not->toBeNull();
    })->with('access layers');

    it('gets the answer of an unknown membership when a new invitation link is asked for it', function (bool $rowLevelSecurity) {
        // Arrange
        Notification::fake();
        $pair = tenantPair();
        $foreignInvitation = TestRecords::membership($pair['other'], User::factory()->create()->id, 'invited');
        $this->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $pair['own'], 'building_id' => null]]);
        onLayer($rowLevelSecurity);

        // Act
        $answers = array_map(
            fn (int $id) => $this->actingAs($pair['user'])->postJson("/api/v1/tenancy/memberships/{$id}/invitation")->assertNotFound()->json(),
            [$foreignInvitation, 999999999],
        );

        // Assert
        expect($answers[0])->toBe($answers[1]);
        Notification::assertNothingSent();
    })->with('access layers');

    it('gets the answer of an unknown organization when its profile is edited', function (bool $rowLevelSecurity) {
        // Arrange
        $pair = tenantPair();
        $this->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $pair['own'], 'building_id' => null]]);
        $foreign = publicIdIn('organizations', $pair['other']);
        onLayer($rowLevelSecurity);

        // Act
        $answers = array_map(
            fn (string $id) => $this->actingAs($pair['user'])->putJson("/api/v1/organizations/{$id}", ['name' => 'Taken over', 'default_locale' => 'bn'])
                ->assertNotFound()->json(),
            [$foreign, str_repeat('0', 26)],
        );

        // Assert
        DB::statement('RESET ROLE');
        expect($answers[0])->toBe($answers[1])
            ->and(DB::table('organizations')->where('id', $pair['other'])->value('name'))->not->toBe('Taken over');
    })->with('access layers');

    it('gets the answer of an unknown membership when changed', function (bool $rowLevelSecurity, string $suffix, array $body) {
        // Arrange
        $pair = tenantPair();
        $foreign = TestRecords::member($pair['other']);
        $this->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $pair['own'], 'building_id' => null]]);
        onLayer($rowLevelSecurity);

        // Act
        $answers = array_map(
            fn (int $id) => $this->actingAs($pair['user'])->putJson("/api/v1/tenancy/memberships/{$id}{$suffix}", $body)->assertNotFound()->json(),
            [$foreign, 999999999],
        );

        // Assert
        DB::statement('RESET ROLE');
        expect($answers[0])->toBe($answers[1])
            ->and(DB::table('organization_memberships')->where('id', $foreign)->value('status'))->toBe('active');
    })->with('access layers')->with([
        'status' => ['', ['status' => 'suspended']],
        'roles' => ['/roles', ['roles' => ['organization.admin']]],
    ]);

    it('gets the answer of an unknown grant when revoked', function (bool $rowLevelSecurity) {
        // Arrange
        $pair = tenantPair();
        $foreign = TestRecords::accessGrant($pair['otherBuilding'], TestRecords::organization());
        $this->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $pair['own'], 'building_id' => null]]);
        onLayer($rowLevelSecurity);

        // Act
        $answers = array_map(
            fn (int $id) => $this->actingAs($pair['user'])->putJson("/api/v1/tenancy/access-grants/{$id}", ['status' => 'revoked'])->assertNotFound()->json(),
            [$foreign, 999999999],
        );

        // Assert
        DB::statement('RESET ROLE');
        expect($answers[0])->toBe($answers[1])
            ->and(DB::table('building_access_grants')->where('id', $foreign)->value('status'))->toBe('active');
    })->with('access layers');

    it('cannot grant another organization\'s building', function (bool $rowLevelSecurity) {
        // Arrange
        $pair = tenantPair();
        $grantee = publicIdIn('organizations', TestRecords::organization());
        $this->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $pair['own'], 'building_id' => null]]);
        $foreign = publicIdIn('buildings', $pair['otherBuilding']);
        onLayer($rowLevelSecurity);

        // Act
        $answers = array_map(
            fn (string $id) => $this->actingAs($pair['user'])->postJson('/api/v1/tenancy/access-grants', [
                'building' => $id, 'grantee' => $grantee, 'access_role' => 'auditor', 'valid_from' => '2026-12-01',
            ])->assertUnprocessable()->json(),
            [$foreign, str_repeat('0', 26)],
        );

        // Assert
        DB::statement('RESET ROLE');
        expect($answers[0])->toBe($answers[1])
            ->and(DB::table('building_access_grants')->where('building_id', $pair['otherBuilding'])->exists())->toBeFalse();
    })->with('access layers');

    it('gets the answer of an unknown placement when changed or ended', function (bool $rowLevelSecurity, string $method, array $body) {
        // Arrange
        $pair = tenantPair();
        $foreign = TestRecords::buildingRole(TestRecords::member($pair['other']), $pair['otherBuilding'], 'building.manager');
        $this->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $pair['own'], 'building_id' => null]]);
        onLayer($rowLevelSecurity);

        // Act
        $answers = array_map(
            fn (int $id) => $this->actingAs($pair['user'])->json($method, "/api/v1/tenancy/building-memberships/{$id}", $body)->assertNotFound()->json(),
            [$foreign, 999999999],
        );

        // Assert
        DB::statement('RESET ROLE');
        expect($answers[0])->toBe($answers[1])
            ->and(DB::table('building_memberships')->where('id', $foreign)->value('status'))->toBe('active')
            ->and(DB::table('building_membership_roles')->where('building_membership_id', $foreign)->count())->toBe(1);
    })->with('access layers')->with([
        'roles' => ['PUT', ['roles' => []]],
        'end' => ['DELETE', []],
    ]);

    it('cannot place another organization\'s member', function (bool $rowLevelSecurity) {
        // Arrange
        $pair = tenantPair();
        $building = TestRecords::building($pair['own']);
        $buildingPublicId = publicIdIn('buildings', $building);
        $foreign = TestRecords::member($pair['other']);
        $this->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $pair['own'], 'building_id' => null]]);
        onLayer($rowLevelSecurity);

        // Act
        $answers = array_map(
            fn (int $id) => $this->actingAs($pair['user'])->postJson('/api/v1/tenancy/building-memberships', ['building' => $buildingPublicId, 'membership' => $id])
                ->assertUnprocessable()->json(),
            [$foreign, 999999999],
        );

        // Assert
        DB::statement('RESET ROLE');
        expect($answers[0])->toBe($answers[1])
            ->and(DB::table('building_memberships')->where('organization_membership_id', $foreign)->exists())->toBeFalse();
    })->with('access layers');

    it('gets the answer of an unknown record when its history is asked for', function (bool $rowLevelSecurity, string $type) {
        // Arrange
        $pair = tenantPair();
        $subscriptionId = TestRecords::buildingSubscription(['building_id' => $pair['otherBuilding']]);
        $foreign = $type === 'subscription' ? $subscriptionId : TestRecords::saasInvoice(['building_subscription_id' => $subscriptionId]);
        $this->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $pair['own'], 'building_id' => null]]);
        onLayer($rowLevelSecurity);

        // Act
        $answers = array_map(
            fn (int $id) => $this->actingAs($pair['user'])->getJson("/api/v1/history/{$type}/{$id}")->assertNotFound()->json(),
            [$foreign, 999999999],
        );

        // Assert
        expect($answers[0])->toBe($answers[1]);
    })->with('access layers')->with(['subscription', 'saas-invoice']);

    it('shows nothing of that organization in the current user', function (bool $rowLevelSecurity) {
        // Arrange
        $pair = tenantPair();
        $foreign = publicIdIn('organizations', $pair['other']);
        onLayer($rowLevelSecurity);

        // Act
        $body = $this->actingAs($pair['user'])->getJson('/api/v1/me')->getContent();

        // Assert
        expect($body)->not->toContain($foreign);
    })->with('access layers');
});
