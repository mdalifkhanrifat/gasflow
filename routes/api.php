<?php

use App\Http\Controllers\Authorization\RoleController;
use App\Http\Controllers\Billing\BillingCalculationController;
use App\Http\Controllers\Billing\BillingCycleController;
use App\Http\Controllers\Billing\BillingCycleStatusController;
use App\Http\Controllers\Billing\BillingDisputeController;
use App\Http\Controllers\Billing\BillingDisputeStatusController;
use App\Http\Controllers\Billing\BillingSettingController;
use App\Http\Controllers\Billing\BillPreviewController;
use App\Http\Controllers\Billing\CreditNoteController;
use App\Http\Controllers\Billing\CreditNoteStatusController;
use App\Http\Controllers\Billing\InvoiceController;
use App\Http\Controllers\Billing\InvoiceStatusController;
use App\Http\Controllers\Billing\PriceDifferenceController;
use App\Http\Controllers\Billing\PriceDifferenceStatusController;
use App\Http\Controllers\Buildings\BuildingController;
use App\Http\Controllers\Buildings\BuildingStatusController;
use App\Http\Controllers\Buildings\FlatController;
use App\Http\Controllers\Buildings\FlatStatusController;
use App\Http\Controllers\Buildings\GasVendorController;
use App\Http\Controllers\Buildings\OccupancyController;
use App\Http\Controllers\Buildings\OccupancyStatusController;
use App\Http\Controllers\Buildings\OwnershipController;
use App\Http\Controllers\Buildings\OwnershipEndController;
use App\Http\Controllers\Buildings\PipelineZoneController;
use App\Http\Controllers\Buildings\SetupAssigneeController;
use App\Http\Controllers\Buildings\SetupTaskController;
use App\Http\Controllers\Buildings\SetupTaskStatusController;
use App\Http\Controllers\Buildings\VendorAssignmentController;
use App\Http\Controllers\Buildings\VendorAssignmentStatusController;
use App\Http\Controllers\Customers\CustomerController;
use App\Http\Controllers\Customers\CustomerStatusController;
use App\Http\Controllers\I18n\LocaleController;
use App\Http\Controllers\Identity\AccountDeviceController;
use App\Http\Controllers\Identity\AccountSessionController;
use App\Http\Controllers\Identity\ActiveSessionController;
use App\Http\Controllers\Identity\ActiveSessionCountController;
use App\Http\Controllers\Identity\CurrentUserController;
use App\Http\Controllers\Identity\TwoFactorResetController;
use App\Http\Controllers\Identity\UserDeviceController;
use App\Http\Controllers\Installations\InstallationAgreementController;
use App\Http\Controllers\Installations\InstallationAgreementStatusController;
use App\Http\Controllers\Installations\InstallmentStatusController;
use App\Http\Controllers\Ledger\LedgerClosingController;
use App\Http\Controllers\Ledger\LedgerEntryController;
use App\Http\Controllers\Ledger\TrialBalanceController;
use App\Http\Controllers\Licensing\LicenseController;
use App\Http\Controllers\Lifecycle\HiddenRecordRestoreController;
use App\Http\Controllers\Lifecycle\OrganizationHistoryController;
use App\Http\Controllers\Lifecycle\RecordHistoryController;
use App\Http\Controllers\Lifecycle\RecycleBinController;
use App\Http\Controllers\Lifecycle\StatusCatalogueController;
use App\Http\Controllers\Metering\MeterAssignmentController;
use App\Http\Controllers\Metering\MeterAssignmentEndController;
use App\Http\Controllers\Metering\MeterController;
use App\Http\Controllers\Metering\MeterHandoverCancellationController;
use App\Http\Controllers\Metering\MeterHandoverController;
use App\Http\Controllers\Metering\MeterHistoryController;
use App\Http\Controllers\Metering\MeterReadingController;
use App\Http\Controllers\Metering\MeterReadingCorrectionController;
use App\Http\Controllers\Metering\MeterReadingDecisionController;
use App\Http\Controllers\Metering\MeterReadingPhotoController;
use App\Http\Controllers\Metering\MeterRemovalController;
use App\Http\Controllers\Metering\MeterReplacementController;
use App\Http\Controllers\Metering\MeterStatusController;
use App\Http\Controllers\Metering\MeterTypeController;
use App\Http\Controllers\Metering\MeterTypeStatusController;
use App\Http\Controllers\Metering\ReadingPeriodController;
use App\Http\Controllers\Metering\ReadingPeriodMeterController;
use App\Http\Controllers\Metering\ReadingPeriodStatusController;
use App\Http\Controllers\Notifications\CustomerMessageController;
use App\Http\Controllers\Notifications\DevicePushController;
use App\Http\Controllers\Notifications\MessageTextController;
use App\Http\Controllers\Notifications\PushKeyController;
use App\Http\Controllers\Organizations\OrganizationController;
use App\Http\Controllers\Organizations\OrganizationDirectoryBuildingController;
use App\Http\Controllers\Organizations\OrganizationDirectoryController;
use App\Http\Controllers\Organizations\OrganizationSettingsController;
use App\Http\Controllers\Payments\CustomerAccountController;
use App\Http\Controllers\Payments\PaymentAllocationController;
use App\Http\Controllers\Payments\PaymentController;
use App\Http\Controllers\Payments\PaymentGatewayController;
use App\Http\Controllers\Payments\PaymentMethodController;
use App\Http\Controllers\Payments\PaymentStatusController;
use App\Http\Controllers\Payments\RefundController;
use App\Http\Controllers\Payments\RefundStatusController;
use App\Http\Controllers\Portal\CustomerBillsController;
use App\Http\Controllers\Portal\GuestInvoiceController;
use App\Http\Controllers\Portal\GuestLinkController;
use App\Http\Controllers\Reconciliation\ReconciliationController;
use App\Http\Controllers\Reconciliation\ReconciliationDecisionController;
use App\Http\Controllers\Reports\ArrearsController;
use App\Http\Controllers\Reports\CashBookController;
use App\Http\Controllers\Reports\DashboardController;
use App\Http\Controllers\Subscriptions\FeatureController;
use App\Http\Controllers\Subscriptions\PlanController;
use App\Http\Controllers\Subscriptions\PlanStatusController;
use App\Http\Controllers\Subscriptions\PlanTemplateController;
use App\Http\Controllers\Subscriptions\PlanVersionController;
use App\Http\Controllers\Subscriptions\PlanVersionStatusController;
use App\Http\Controllers\Subscriptions\PlatformSaasInvoiceController;
use App\Http\Controllers\Subscriptions\PlatformSaasInvoiceStatusController;
use App\Http\Controllers\Subscriptions\PlatformSaasPaymentController;
use App\Http\Controllers\Subscriptions\PlatformSaasPaymentStatusController;
use App\Http\Controllers\Subscriptions\PlatformSubscriptionController;
use App\Http\Controllers\Subscriptions\PlatformSubscriptionPlanController;
use App\Http\Controllers\Subscriptions\PlatformSubscriptionRenewalController;
use App\Http\Controllers\Subscriptions\PlatformSubscriptionStatusController;
use App\Http\Controllers\Subscriptions\SaasInvoiceController;
use App\Http\Controllers\Subscriptions\SubscriptionController;
use App\Http\Controllers\Supply\SupplyChangeController;
use App\Http\Controllers\Supply\SupplyChangeStatusController;
use App\Http\Controllers\Supply\SupplyReceiptController;
use App\Http\Controllers\Supply\SupplyReceiptStatusController;
use App\Http\Controllers\Tariffs\ChargeRuleController;
use App\Http\Controllers\Tariffs\ChargeRuleEndController;
use App\Http\Controllers\Tariffs\ChargeRuleStatusController;
use App\Http\Controllers\Tariffs\TariffController;
use App\Http\Controllers\Tariffs\TariffEffectController;
use App\Http\Controllers\Tariffs\TariffStatusController;
use App\Http\Controllers\Tenancy\AccessGrantController;
use App\Http\Controllers\Tenancy\BuildingContextController;
use App\Http\Controllers\Tenancy\BuildingMembershipController;
use App\Http\Controllers\Tenancy\InvitationController;
use App\Http\Controllers\Tenancy\MembershipController;
use App\Http\Controllers\Tenancy\MembershipInvitationController;
use App\Http\Controllers\Tenancy\MembershipRoleController;
use App\Http\Controllers\Tenancy\OrganizationContextController;
use App\Http\Controllers\Tenancy\PlacementCandidateController;
use App\Http\Controllers\Tenancy\PlatformSwitchController;
use App\Http\Controllers\Tenancy\TenantContextController;
use Illuminate\Support\Facades\Route;

Route::group(['prefix' => 'v1', 'middleware' => 'web'], function (): void {
    Route::get('locale', [LocaleController::class, 'show'])->name('api.locale.show');
    Route::put('locale', [LocaleController::class, 'update'])->name('api.locale.update');
    Route::get('statuses', StatusCatalogueController::class)->name('api.statuses.index');

    // An invitation's signed link, opened before anyone signs in (D64-1).
    Route::middleware(['signed:relative', 'throttle:10,1'])->whereNumber('membership')->group(function (): void {
        Route::get('invitations/{membership}', [InvitationController::class, 'show'])->name('api.invitations.show');
        Route::put('invitations/{membership}', [InvitationController::class, 'update'])->name('api.invitations.update');
    });

    // The bill of a link, for whoever has it (Phase 10A).
    Route::get('guest/invoice', [GuestInvoiceController::class, 'show'])->middleware('throttle:30,1')->name('api.guest.invoice.show');
    // A customer's own bills, by the meter number and their mobile number (V7.84).
    Route::post('guest/bills', [CustomerBillsController::class, 'store'])->middleware('throttle:20,1')->name('api.guest.bills.store');

    Route::middleware('auth')->group(function (): void {
        Route::get('me', [CurrentUserController::class, 'show'])->name('api.me.show');
        Route::get('me/sessions', [AccountSessionController::class, 'index'])->name('api.me.sessions.index');
        Route::delete('me/sessions/{session}', [AccountSessionController::class, 'destroy'])
            ->whereNumber('session')
            ->name('api.me.sessions.destroy');
        Route::get('me/devices', [AccountDeviceController::class, 'index'])->name('api.me.devices.index');
        Route::delete('me/devices/{deviceUuid}', [AccountDeviceController::class, 'destroy'])
            ->whereUuid('deviceUuid')
            ->name('api.me.devices.destroy');

        Route::put('devices/{deviceUuid}', [UserDeviceController::class, 'update'])
            ->whereUuid('deviceUuid')
            ->name('api.devices.update');
        Route::put('devices/{deviceUuid}/push', [DevicePushController::class, 'update'])
            ->whereUuid('deviceUuid')
            ->name('api.devices.push.update');
        Route::delete('devices/{deviceUuid}/push', [DevicePushController::class, 'destroy'])
            ->whereUuid('deviceUuid')
            ->name('api.devices.push.destroy');
        Route::get('push-key', [PushKeyController::class, 'show'])->name('api.push-key.show');

        Route::post('users/{user}/two-factor-reset', [TwoFactorResetController::class, 'store'])
            ->middleware('password.confirm')
            ->name('api.users.two-factor-reset.store');

        Route::get('organizations', [OrganizationController::class, 'index'])->name('api.organizations.index');
        Route::post('organizations', [OrganizationController::class, 'store'])->name('api.organizations.store');
        Route::put('organizations/{organization}', [OrganizationController::class, 'update'])->name('api.organizations.update');

        // The license of this installation: platform.license.manage (Phase 11G).
        Route::get('platform/license', [LicenseController::class, 'show'])->name('api.platform.license.show');
        Route::put('platform/license', [LicenseController::class, 'update'])->name('api.platform.license.update');

        // The platform's organization directory: every organization, read through narrow lookups (D73-4).
        Route::get('platform/organizations', [OrganizationDirectoryController::class, 'index'])->name('api.platform.organizations.index');
        Route::get('platform/organizations/{organization}/buildings', [OrganizationDirectoryBuildingController::class, 'index'])
            ->name('api.platform.organizations.buildings.index');

        // The plan catalogue (D75): offered plans for every signed-in user, drafts and writes for the platform.
        Route::get('features', [FeatureController::class, 'index'])->name('api.features.index');
        Route::get('payment-methods', [PaymentMethodController::class, 'index'])->name('api.payment-methods.index');
        Route::get('plans', [PlanController::class, 'index'])->name('api.plans.index');
        Route::post('plans', [PlanController::class, 'store'])->name('api.plans.store');
        Route::where(['plan' => '[A-Z0-9_]+', 'version' => '[0-9]+'])->group(function (): void {
            Route::get('plans/{plan}', [PlanController::class, 'show'])->name('api.plans.show');
            Route::put('plans/{plan}', [PlanController::class, 'update'])->name('api.plans.update');
            Route::put('plans/{plan}/status', [PlanStatusController::class, 'update'])->name('api.plans.status.update');
            Route::put('plans/{plan}/templates', [PlanTemplateController::class, 'update'])->name('api.plans.templates.update');
            Route::post('plans/{plan}/versions', [PlanVersionController::class, 'store'])->name('api.plans.versions.store');
            Route::put('plans/{plan}/versions/{version}', [PlanVersionController::class, 'update'])->name('api.plans.versions.update');
            Route::delete('plans/{plan}/versions/{version}', [PlanVersionController::class, 'destroy'])->name('api.plans.versions.destroy');
            Route::put('plans/{plan}/versions/{version}/status', [PlanVersionStatusController::class, 'update'])->name('api.plans.versions.status.update');
        });

        // The meter type catalogue (D80, Phase 7B): active types for every signed-in user; all and the writes for the platform.
        Route::get('meter-types', [MeterTypeController::class, 'index'])->name('api.meter-types.index');
        Route::post('meter-types', [MeterTypeController::class, 'store'])->name('api.meter-types.store');
        Route::where(['meterType' => '[a-z][a-z0-9_]*'])->group(function (): void {
            Route::put('meter-types/{meterType}', [MeterTypeController::class, 'update'])->name('api.meter-types.update');
            Route::put('meter-types/{meterType}/status', [MeterTypeStatusController::class, 'update'])->name('api.meter-types.status.update');
        });

        // Building subscriptions (D77): the platform's every one, an owner's of its own buildings.
        Route::get('platform/subscriptions', [PlatformSubscriptionController::class, 'index'])->name('api.platform.subscriptions.index');
        Route::post('platform/subscriptions', [PlatformSubscriptionController::class, 'store'])->name('api.platform.subscriptions.store');
        Route::whereNumber('subscription')->group(function (): void {
            Route::put('platform/subscriptions/{subscription}/status', [PlatformSubscriptionStatusController::class, 'update'])
                ->name('api.platform.subscriptions.status.update');
            Route::put('platform/subscriptions/{subscription}/renewal', [PlatformSubscriptionRenewalController::class, 'update'])
                ->name('api.platform.subscriptions.renewal.update');
            Route::post('platform/subscriptions/{subscription}/plan-change', [PlatformSubscriptionPlanController::class, 'store'])
                ->name('api.platform.subscriptions.plan-change.store');
        });
        Route::get('subscriptions', [SubscriptionController::class, 'index'])->name('api.subscriptions.index');

        // SaaS invoices (V7.37): the platform's every one, an owner's of its own buildings.
        Route::get('platform/saas-invoices', [PlatformSaasInvoiceController::class, 'index'])->name('api.platform.saas-invoices.index');
        Route::post('platform/saas-invoices', [PlatformSaasInvoiceController::class, 'store'])->name('api.platform.saas-invoices.store');
        Route::get('saas-invoices', [SaasInvoiceController::class, 'index'])->name('api.saas-invoices.index');
        Route::whereNumber('invoice')->group(function (): void {
            Route::get('platform/saas-invoices/{invoice}', [PlatformSaasInvoiceController::class, 'show'])->name('api.platform.saas-invoices.show');
            Route::get('saas-invoices/{invoice}', [SaasInvoiceController::class, 'show'])->name('api.saas-invoices.show');
            Route::put('platform/saas-invoices/{invoice}/status', [PlatformSaasInvoiceStatusController::class, 'update'])
                ->name('api.platform.saas-invoices.status.update');
            Route::post('platform/saas-invoices/{invoice}/payments', [PlatformSaasPaymentController::class, 'store'])
                ->name('api.platform.saas-invoices.payments.store');
            Route::put('platform/saas-invoices/{invoice}/payments/{payment}/status', [PlatformSaasPaymentStatusController::class, 'update'])
                ->whereNumber('payment')
                ->name('api.platform.saas-invoices.payments.status.update');
        });

        // The generic recycle bin (D78): hidden rows by table, restored with a reason.
        Route::where(['entity' => '[a-z][a-z0-9_]*', 'recordKey' => '[A-Za-z0-9_.:-]+'])->group(function (): void {
            Route::get('recycle-bin', [RecycleBinController::class, 'index'])->name('api.recycle-bin.index');
            Route::get('recycle-bin/{entity}', [RecycleBinController::class, 'show'])->name('api.recycle-bin.show');
            Route::post('recycle-bin/{entity}/{recordKey}/restore', [HiddenRecordRestoreController::class, 'store'])->name('api.recycle-bin.restore');
        });

        // Who changed what in the whole organization: audit.view (Phase 11D).
        Route::get('history', [OrganizationHistoryController::class, 'index'])->name('api.organization-history.index');

        // Who changed what in a record, for whoever may read it (D78-3).
        Route::get('history/{type}/{record}', [RecordHistoryController::class, 'index'])
            ->where('type', '[a-z-]+')
            ->whereNumber('record')
            ->name('api.history.index');

        // Buildings (D80-6B): the context organization's own and granted ones.
        Route::get('buildings', [BuildingController::class, 'index'])->name('api.buildings.index');
        Route::post('buildings', [BuildingController::class, 'store'])->name('api.buildings.store');
        Route::get('buildings/{building}', [BuildingController::class, 'show'])->name('api.buildings.show');
        Route::put('buildings/{building}', [BuildingController::class, 'update'])->name('api.buildings.update');
        Route::delete('buildings/{building}', [BuildingController::class, 'destroy'])->name('api.buildings.destroy');
        Route::put('buildings/{building}/status', [BuildingStatusController::class, 'update'])->name('api.buildings.status.update');
        // The flats of a building (D80-6C): read with flat.view there, written with flat.manage.
        Route::get('buildings/{building}/flats', [FlatController::class, 'index'])->name('api.buildings.flats.index');
        Route::post('buildings/{building}/flats', [FlatController::class, 'store'])->name('api.buildings.flats.store');
        Route::whereNumber('flat')->group(function (): void {
            Route::put('buildings/{building}/flats/{flat}', [FlatController::class, 'update'])->name('api.buildings.flats.update');
            Route::delete('buildings/{building}/flats/{flat}', [FlatController::class, 'destroy'])->name('api.buildings.flats.destroy');
            Route::put('buildings/{building}/flats/{flat}/status', [FlatStatusController::class, 'update'])->name('api.buildings.flats.status.update');
        });
        // Who lives in a flat over time (D80-6E): occupancy.view there; written as the flats, each with its own customers.
        Route::whereNumber(['flat', 'occupancy'])->group(function (): void {
            Route::get('buildings/{building}/flats/{flat}/occupancies', [OccupancyController::class, 'index'])->name('api.buildings.flats.occupancies.index');
            Route::post('buildings/{building}/flats/{flat}/occupancies', [OccupancyController::class, 'store'])->name('api.buildings.flats.occupancies.store');
            Route::put('buildings/{building}/flats/{flat}/occupancies/{occupancy}/status', [OccupancyStatusController::class, 'update'])
                ->name('api.buildings.flats.occupancies.status.update');
        });
        // The meters of a building (D80-7C): meter.view there; written as the flats, with meter.manage.
        Route::get('buildings/{building}/meters', [MeterController::class, 'index'])->name('api.buildings.meters.index');
        Route::post('buildings/{building}/meters', [MeterController::class, 'store'])->name('api.buildings.meters.store');
        Route::whereNumber(['meter', 'assignment'])->group(function (): void {
            Route::put('buildings/{building}/meters/{meter}', [MeterController::class, 'update'])->name('api.buildings.meters.update');
            Route::delete('buildings/{building}/meters/{meter}', [MeterController::class, 'destroy'])->name('api.buildings.meters.destroy');
            Route::put('buildings/{building}/meters/{meter}/status', [MeterStatusController::class, 'update'])->name('api.buildings.meters.status.update');
            Route::get('buildings/{building}/meters/{meter}/history', [MeterHistoryController::class, 'show'])->name('api.buildings.meters.history.show');
            Route::post('buildings/{building}/meters/{meter}/assignments', [MeterAssignmentController::class, 'store'])->name('api.buildings.meters.assignments.store');
            Route::put('buildings/{building}/meters/{meter}/assignments/{assignment}/end', [MeterAssignmentEndController::class, 'update'])
                ->name('api.buildings.meters.assignments.end');
            // Whom the meter is billed to over time (D80-7D); reading it needs occupancy.view too.
            Route::get('buildings/{building}/meters/{meter}/handovers', [MeterHandoverController::class, 'index'])->name('api.buildings.meters.handovers.index');
            Route::post('buildings/{building}/meters/{meter}/handovers', [MeterHandoverController::class, 'store'])->name('api.buildings.meters.handovers.store');
            Route::put('buildings/{building}/meters/{meter}/handovers/{handover}/cancellation', [MeterHandoverCancellationController::class, 'update'])
                ->name('api.buildings.meters.handovers.cancellation.update');
            Route::put('buildings/{building}/meters/{meter}/removal', [MeterRemovalController::class, 'update'])->name('api.buildings.meters.removal.update');
            Route::post('buildings/{building}/meters/{meter}/replacement', [MeterReplacementController::class, 'store'])->name('api.buildings.meters.replacement.store');
        });
        // The gas a vendor bought for a building (D80-7G): gas_supply.view there; written with gas_supply.record.
        Route::get('buildings/{building}/gas-supply-receipts', [SupplyReceiptController::class, 'index'])->name('api.buildings.gas-supply-receipts.index');
        Route::post('buildings/{building}/gas-supply-receipts', [SupplyReceiptController::class, 'store'])->name('api.buildings.gas-supply-receipts.store');
        Route::whereNumber('receipt')->group(function (): void {
            Route::put('buildings/{building}/gas-supply-receipts/{receipt}', [SupplyReceiptController::class, 'update'])
                ->name('api.buildings.gas-supply-receipts.update');
            Route::put('buildings/{building}/gas-supply-receipts/{receipt}/status', [SupplyReceiptStatusController::class, 'update'])
                ->name('api.buildings.gas-supply-receipts.status.update');
        });
        // When a building got other gas (Phase 8D): gas_supply.view there; recorded with gas_supply.record by the
        // building's own organization, verified and cancelled with supply_change.verify.
        Route::get('buildings/{building}/supply-changes', [SupplyChangeController::class, 'index'])->name('api.buildings.supply-changes.index');
        Route::post('buildings/{building}/supply-changes', [SupplyChangeController::class, 'store'])->name('api.buildings.supply-changes.store');
        Route::put('buildings/{building}/supply-changes/{change}/status', [SupplyChangeStatusController::class, 'update'])
            ->whereNumber('change')->name('api.buildings.supply-changes.status.update');
        // What gas costs in a building and how often it is billed (Phase 8A): tariff.view there; drafted with
        // tariff.manage by the gas vendor that bills it, approved and scheduled with tariff.approve.
        Route::get('buildings/{building}/tariffs', [TariffController::class, 'index'])->name('api.buildings.tariffs.index');
        Route::post('buildings/{building}/tariffs', [TariffController::class, 'store'])->name('api.buildings.tariffs.store');
        Route::get('buildings/{building}/charge-rules', [ChargeRuleController::class, 'index'])->name('api.buildings.charge-rules.index');
        Route::post('buildings/{building}/charge-rules', [ChargeRuleController::class, 'store'])->name('api.buildings.charge-rules.store');
        Route::get('buildings/{building}/billing-settings', [BillingSettingController::class, 'index'])->name('api.buildings.billing-settings.index');
        Route::post('buildings/{building}/billing-settings', [BillingSettingController::class, 'store'])->name('api.buildings.billing-settings.store');
        Route::whereNumber(['tariff', 'charge', 'setting'])->group(function (): void {
            Route::put('buildings/{building}/tariffs/{tariff}', [TariffController::class, 'update'])->name('api.buildings.tariffs.update');
            Route::put('buildings/{building}/tariffs/{tariff}/status', [TariffStatusController::class, 'update'])->name('api.buildings.tariffs.status.update');
            Route::get('buildings/{building}/tariffs/{tariff}/price-differences', [TariffEffectController::class, 'show'])
                ->name('api.buildings.tariffs.price-differences.show');
            Route::put('buildings/{building}/charge-rules/{charge}', [ChargeRuleController::class, 'update'])->name('api.buildings.charge-rules.update');
            Route::put('buildings/{building}/charge-rules/{charge}/status', [ChargeRuleStatusController::class, 'update'])->name('api.buildings.charge-rules.status.update');
            Route::put('buildings/{building}/charge-rules/{charge}/last-day', [ChargeRuleEndController::class, 'update'])->name('api.buildings.charge-rules.last-day.update');
            Route::delete('buildings/{building}/billing-settings/{setting}', [BillingSettingController::class, 'destroy'])->name('api.buildings.billing-settings.destroy');
        });
        // The reading periods of a building (D80-7E): reading.view there; written with reading_period.manage, where meters are.
        // The monthly bills of a building (Phase 8B): billing.view there; previewed and drafted with billing.manage
        // by the gas vendor that bills them, moved on with the permission of each move.
        Route::get('buildings/{building}/billing-cycles', [BillingCycleController::class, 'index'])->name('api.buildings.billing-cycles.index');
        Route::post('buildings/{building}/billing-cycles', [BillingCycleController::class, 'store'])->name('api.buildings.billing-cycles.store');
        Route::get('buildings/{building}/invoices', [InvoiceController::class, 'index'])->name('api.buildings.invoices.index');
        Route::get('buildings/{building}/invoices/{invoice}', [InvoiceController::class, 'show'])->name('api.buildings.invoices.show');
        Route::put('buildings/{building}/invoices/{invoice}/status', [InvoiceStatusController::class, 'update'])->name('api.buildings.invoices.status.update');
        // Corrections of issued invoices (Phase 8C): read as the invoices; written by the vendor that billed them.
        Route::get('buildings/{building}/credit-notes', [CreditNoteController::class, 'index'])->name('api.buildings.credit-notes.index');
        Route::post('buildings/{building}/invoices/{invoice}/credit-notes', [CreditNoteController::class, 'store'])->name('api.buildings.invoices.credit-notes.store');
        Route::get('buildings/{building}/payments', [PaymentController::class, 'index'])->name('api.buildings.payments.index');
        Route::post('buildings/{building}/payments', [PaymentController::class, 'store'])->name('api.buildings.payments.store');
        Route::get('buildings/{building}/payments/{payment}', [PaymentController::class, 'show'])->name('api.buildings.payments.show');
        Route::put('buildings/{building}/payments/{payment}/status', [PaymentStatusController::class, 'update'])->name('api.buildings.payments.status.update');
        Route::post('buildings/{building}/payments/{payment}/allocations', [PaymentAllocationController::class, 'store'])->name('api.buildings.payments.allocations.store');
        Route::post('buildings/{building}/payments/{payment}/refunds', [RefundController::class, 'store'])->name('api.buildings.payments.refunds.store');
        Route::get('buildings/{building}/refunds', [RefundController::class, 'index'])->name('api.buildings.refunds.index');
        Route::put('buildings/{building}/refunds/{refund}/status', [RefundStatusController::class, 'update'])->whereNumber('refund')->name('api.buildings.refunds.status.update');
        Route::get('buildings/{building}/customers/{customer}/account', [CustomerAccountController::class, 'show'])->whereNumber('customer')->name('api.buildings.customers.account.show');
        Route::get('buildings/{building}/billing-disputes', [BillingDisputeController::class, 'index'])->name('api.buildings.billing-disputes.index');
        Route::post('buildings/{building}/invoices/{invoice}/disputes', [BillingDisputeController::class, 'store'])->name('api.buildings.invoices.disputes.store');
        // What its vendor told the customers by SMS and email (Phase 10C).
        Route::get('buildings/{building}/customer-messages', [CustomerMessageController::class, 'index'])->name('api.buildings.customer-messages.index');
        // The link that opens one bill without signing in (Phase 10A).
        Route::singleton('buildings.invoices.link', GuestLinkController::class)->creatable()->only(['show', 'store', 'destroy'])->names('api.buildings.invoices.link');
        // Installation costs paid in installments on those bills (Phase 8E): read as the invoices; drafted with
        // billing.manage by the vendor that collects them, moved on with the permission of each step.
        Route::get('buildings/{building}/installation-agreements', [InstallationAgreementController::class, 'index'])->name('api.buildings.installation-agreements.index');
        Route::post('buildings/{building}/installation-agreements', [InstallationAgreementController::class, 'store'])->name('api.buildings.installation-agreements.store');
        Route::whereNumber(['agreement', 'installment'])->group(function (): void {
            Route::get('buildings/{building}/installation-agreements/{agreement}', [InstallationAgreementController::class, 'show'])
                ->name('api.buildings.installation-agreements.show');
            Route::put('buildings/{building}/installation-agreements/{agreement}', [InstallationAgreementController::class, 'update'])
                ->name('api.buildings.installation-agreements.update');
            Route::put('buildings/{building}/installation-agreements/{agreement}/status', [InstallationAgreementStatusController::class, 'update'])
                ->name('api.buildings.installation-agreements.status.update');
            Route::put('buildings/{building}/installation-agreements/{agreement}/installments/{installment}/status', [InstallmentStatusController::class, 'update'])
                ->name('api.buildings.installation-agreements.installments.status.update');
        });
        // What back-dated rates change on them (Phase 8C-3): settled with tariff.retro.
        Route::get('buildings/{building}/price-differences', [PriceDifferenceController::class, 'index'])->name('api.buildings.price-differences.index');
        Route::put('buildings/{building}/price-differences', [PriceDifferenceController::class, 'update'])->name('api.buildings.price-differences.update');
        Route::whereNumber(['note', 'dispute', 'difference'])->group(function (): void {
            Route::put('buildings/{building}/price-differences/{difference}/status', [PriceDifferenceStatusController::class, 'update'])
                ->name('api.buildings.price-differences.status.update');
            Route::put('buildings/{building}/credit-notes/{note}/status', [CreditNoteStatusController::class, 'update'])
                ->name('api.buildings.credit-notes.status.update');
            Route::put('buildings/{building}/billing-disputes/{dispute}/status', [BillingDisputeStatusController::class, 'update'])
                ->name('api.buildings.billing-disputes.status.update');
        });
        Route::whereNumber(['cycle', 'period'])->group(function (): void {
            Route::get('buildings/{building}/reading-periods/{period}/bill-preview', [BillPreviewController::class, 'show'])
                ->name('api.buildings.reading-periods.bill-preview.show');
            Route::get('buildings/{building}/billing-cycles/{cycle}', [BillingCycleController::class, 'show'])->name('api.buildings.billing-cycles.show');
            Route::put('buildings/{building}/billing-cycles/{cycle}/status', [BillingCycleStatusController::class, 'update'])
                ->name('api.buildings.billing-cycles.status.update');
            Route::put('buildings/{building}/billing-cycles/{cycle}/calculation', [BillingCalculationController::class, 'update'])
                ->name('api.buildings.billing-cycles.calculation.update');
            Route::get('buildings/{building}/billing-cycles/{cycle}/invoices', [InvoiceController::class, 'index'])
                ->name('api.buildings.billing-cycles.invoices.index');
        });
        Route::get('buildings/{building}/reading-periods', [ReadingPeriodController::class, 'index'])->name('api.buildings.reading-periods.index');
        Route::post('buildings/{building}/reading-periods', [ReadingPeriodController::class, 'store'])->name('api.buildings.reading-periods.store');
        Route::whereNumber('period')->group(function (): void {
            Route::get('buildings/{building}/reading-periods/{period}', [ReadingPeriodController::class, 'show'])->name('api.buildings.reading-periods.show');
            Route::get('buildings/{building}/reading-periods/{period}/meters', [ReadingPeriodMeterController::class, 'index'])
                ->name('api.buildings.reading-periods.meters.index');
            Route::put('buildings/{building}/reading-periods/{period}/status', [ReadingPeriodStatusController::class, 'update'])
                ->name('api.buildings.reading-periods.status.update');
            // Its main meter against the others: reconciliation.view there; made and decided with reconciliation.review.
            Route::get('buildings/{building}/reading-periods/{period}/reconciliation', [ReconciliationController::class, 'show'])
                ->name('api.buildings.reading-periods.reconciliation.show');
            Route::post('buildings/{building}/reading-periods/{period}/reconciliation', [ReconciliationController::class, 'store'])
                ->name('api.buildings.reading-periods.reconciliation.store');
            Route::put('buildings/{building}/reading-periods/{period}/reconciliation/decision', [ReconciliationDecisionController::class, 'update'])
                ->name('api.buildings.reading-periods.reconciliation.decision.update');
            // Its readings: reading.submit takes them, meter_reading.approve decides, meter_reading.revise replaces an approved one.
            Route::post('buildings/{building}/reading-periods/{period}/readings', [MeterReadingController::class, 'store'])
                ->name('api.buildings.reading-periods.readings.store');
            Route::whereNumber('reading')->group(function (): void {
                Route::get('buildings/{building}/reading-periods/{period}/readings/{reading}', [MeterReadingController::class, 'show'])
                    ->name('api.buildings.reading-periods.readings.show');
                Route::put('buildings/{building}/reading-periods/{period}/readings/{reading}', [MeterReadingController::class, 'update'])
                    ->name('api.buildings.reading-periods.readings.update');
                Route::put('buildings/{building}/reading-periods/{period}/readings/{reading}/decision', [MeterReadingDecisionController::class, 'update'])
                    ->name('api.buildings.reading-periods.readings.decision.update');
                Route::post('buildings/{building}/reading-periods/{period}/readings/{reading}/correction', [MeterReadingCorrectionController::class, 'store'])
                    ->name('api.buildings.reading-periods.readings.correction.store');
                Route::get('buildings/{building}/reading-periods/{period}/readings/{reading}/photo', [MeterReadingPhotoController::class, 'show'])
                    ->name('api.buildings.reading-periods.readings.photo.show');
                Route::post('buildings/{building}/reading-periods/{period}/readings/{reading}/photo', [MeterReadingPhotoController::class, 'store'])
                    ->name('api.buildings.reading-periods.readings.photo.store');
            });
        });
        // The owners of a building over time (D80-6D): ownership.view there; only the owner organization writes them.
        Route::get('buildings/{building}/ownerships', [OwnershipController::class, 'index'])->name('api.buildings.ownerships.index');
        Route::post('buildings/{building}/ownerships', [OwnershipController::class, 'store'])->name('api.buildings.ownerships.store');
        Route::whereNumber('ownership')->group(function (): void {
            Route::put('buildings/{building}/ownerships/{ownership}', [OwnershipController::class, 'update'])->name('api.buildings.ownerships.update');
            Route::put('buildings/{building}/ownerships/{ownership}/end', [OwnershipEndController::class, 'update'])->name('api.buildings.ownerships.end');
        });
        // Its gas vendors over time (D80-6D): as the owners; a vendor comes from the gas vendor directory.
        Route::get('gas-vendors', [GasVendorController::class, 'index'])->name('api.gas-vendors.index');
        Route::get('buildings/{building}/vendor-assignments', [VendorAssignmentController::class, 'index'])->name('api.buildings.vendor-assignments.index');
        Route::post('buildings/{building}/vendor-assignments', [VendorAssignmentController::class, 'store'])->name('api.buildings.vendor-assignments.store');
        Route::put('buildings/{building}/vendor-assignments/{assignment}/status', [VendorAssignmentStatusController::class, 'update'])
            ->whereNumber('assignment')->name('api.buildings.vendor-assignments.status.update');
        // System Setup (D80-6F): pipeline zones, read with setup.view there; written as the flats where the plan has module.system_setup.
        Route::get('buildings/{building}/pipeline-zones', [PipelineZoneController::class, 'index'])->name('api.buildings.pipeline-zones.index');
        Route::post('buildings/{building}/pipeline-zones', [PipelineZoneController::class, 'store'])->name('api.buildings.pipeline-zones.store');
        Route::whereNumber('zone')->group(function (): void {
            Route::put('buildings/{building}/pipeline-zones/{zone}', [PipelineZoneController::class, 'update'])->name('api.buildings.pipeline-zones.update');
            Route::delete('buildings/{building}/pipeline-zones/{zone}', [PipelineZoneController::class, 'destroy'])->name('api.buildings.pipeline-zones.destroy');
        });
        // Its setup tasks: as the zones; the assignee comes from the writer's organization (setup-assignees).
        Route::get('buildings/{building}/setup-tasks', [SetupTaskController::class, 'index'])->name('api.buildings.setup-tasks.index');
        Route::post('buildings/{building}/setup-tasks', [SetupTaskController::class, 'store'])->name('api.buildings.setup-tasks.store');
        Route::get('buildings/{building}/setup-assignees', [SetupAssigneeController::class, 'index'])->name('api.buildings.setup-assignees.index');
        Route::whereNumber('task')->group(function (): void {
            Route::put('buildings/{building}/setup-tasks/{task}', [SetupTaskController::class, 'update'])->name('api.buildings.setup-tasks.update');
            Route::put('buildings/{building}/setup-tasks/{task}/status', [SetupTaskStatusController::class, 'update'])->name('api.buildings.setup-tasks.status.update');
        });

        // Customers (D80-6C): the context organization's own; a role in any of its buildings counts.
        Route::get('customers', [CustomerController::class, 'index'])->name('api.customers.index');
        Route::post('customers', [CustomerController::class, 'store'])->name('api.customers.store');
        Route::put('customers/{customer}', [CustomerController::class, 'update'])->name('api.customers.update');
        Route::delete('customers/{customer}', [CustomerController::class, 'destroy'])->name('api.customers.destroy');
        Route::put('customers/{customer}/status', [CustomerStatusController::class, 'update'])->name('api.customers.status.update');

        Route::get('tenancy/context', [TenantContextController::class, 'show'])->name('api.tenancy.context.show');
        // The books of the request's organization (Phase 9G): read and closed month by month with ledger.close.
        Route::get('ledger/trial-balance', [TrialBalanceController::class, 'show'])->name('api.ledger.trial-balance.show');
        Route::get('ledger/accounts/{account}/entries', [LedgerEntryController::class, 'index'])->name('api.ledger.accounts.entries.index');
        Route::post('ledger/closings', [LedgerClosingController::class, 'store'])->name('api.ledger.closings.store');
        // The first page after signing in: each part as far as the user reads it (Phase 11C).
        Route::get('dashboard', [DashboardController::class, 'show'])->name('api.dashboard.show');
        // Money reports (Phase 11B): billing.view, a building role sees its own buildings.
        Route::get('reports/cash-book', [CashBookController::class, 'show'])->name('api.reports.cash-book.show');
        Route::get('reports/arrears', [ArrearsController::class, 'show'])->name('api.reports.arrears.show');
        // The Settings page (D73-7): the organization's defaults and the security rules.
        Route::get('tenancy/settings', [OrganizationSettingsController::class, 'show'])->name('api.tenancy.settings.show');
        Route::put('tenancy/settings', [OrganizationSettingsController::class, 'update'])->name('api.tenancy.settings.update');
        Route::get('tenancy/message-texts', [MessageTextController::class, 'index'])->name('api.tenancy.message-texts.index');
        Route::put('tenancy/message-texts/{event}/{channel}/{locale}', [MessageTextController::class, 'update'])->name('api.tenancy.message-texts.update');
        Route::delete('tenancy/message-texts/{event}/{channel}/{locale}', [MessageTextController::class, 'destroy'])->name('api.tenancy.message-texts.destroy');
        Route::get('tenancy/payment-gateways', [PaymentGatewayController::class, 'index'])->name('api.tenancy.payment-gateways.index');
        Route::put('tenancy/payment-gateways/{provider}', [PaymentGatewayController::class, 'update'])->name('api.tenancy.payment-gateways.update');
        Route::put('tenancy/organization', [OrganizationContextController::class, 'update'])->name('api.tenancy.organization.update');
        Route::get('tenancy/buildings', [BuildingContextController::class, 'index'])->name('api.tenancy.buildings.index');
        Route::put('tenancy/building', [BuildingContextController::class, 'update'])->name('api.tenancy.building.update');
        Route::get('roles', [RoleController::class, 'index'])->name('api.roles.index');
        Route::get('tenancy/active-sessions', [ActiveSessionController::class, 'index'])->name('api.tenancy.active-sessions.index');
        Route::get('tenancy/active-session-counts', [ActiveSessionCountController::class, 'index'])->name('api.tenancy.active-session-counts.index');
        Route::get('tenancy/memberships', [MembershipController::class, 'index'])->name('api.tenancy.memberships.index');
        Route::post('tenancy/memberships', [MembershipController::class, 'store'])->name('api.tenancy.memberships.store');
        Route::put('tenancy/memberships/{membership}', [MembershipController::class, 'update'])
            ->whereNumber('membership')
            ->name('api.tenancy.memberships.update');
        Route::put('tenancy/memberships/{membership}/roles', [MembershipRoleController::class, 'update'])
            ->whereNumber('membership')
            ->name('api.tenancy.memberships.roles.update');
        Route::post('tenancy/memberships/{membership}/invitation', [MembershipInvitationController::class, 'store'])
            ->whereNumber('membership')
            ->name('api.tenancy.memberships.invitation.store');
        Route::get('tenancy/access-grants', [AccessGrantController::class, 'index'])->name('api.tenancy.access-grants.index');
        Route::post('tenancy/access-grants', [AccessGrantController::class, 'store'])->name('api.tenancy.access-grants.store');
        Route::put('tenancy/access-grants/{grant}', [AccessGrantController::class, 'update'])
            ->whereNumber('grant')
            ->name('api.tenancy.access-grants.update');
        Route::get('tenancy/placement-candidates', [PlacementCandidateController::class, 'index'])->name('api.tenancy.placement-candidates.index');
        Route::get('tenancy/building-memberships', [BuildingMembershipController::class, 'index'])->name('api.tenancy.building-memberships.index');
        Route::post('tenancy/building-memberships', [BuildingMembershipController::class, 'store'])->name('api.tenancy.building-memberships.store');
        Route::put('tenancy/building-memberships/{buildingMembership}', [BuildingMembershipController::class, 'update'])
            ->whereNumber('buildingMembership')
            ->name('api.tenancy.building-memberships.update');
        Route::delete('tenancy/building-memberships/{buildingMembership}', [BuildingMembershipController::class, 'destroy'])
            ->whereNumber('buildingMembership')
            ->name('api.tenancy.building-memberships.destroy');
        Route::put('tenancy/platform-switch', [PlatformSwitchController::class, 'update'])->name('api.tenancy.platform-switch.update');
        Route::delete('tenancy/platform-switch', [PlatformSwitchController::class, 'destroy'])->name('api.tenancy.platform-switch.destroy');
    });
});
