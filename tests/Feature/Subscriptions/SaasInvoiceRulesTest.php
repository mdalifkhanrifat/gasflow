<?php

/**
 * A SaaS invoice bills a running subscription in its plan's currency and
 * follows its own state machine (owner decision D73-3, design V7.37).
 */

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

function moveSaasInvoice(int $invoiceId, string $status): void
{
    DB::table('saas_invoices')->where('id', $invoiceId)->update(['status' => $status]);
}

describe('a SaaS invoice', function () {
    it('moves along its state machine', function (string $from, string $to) {
        // Arrange
        $id = TestRecords::saasInvoice(['status' => $from]);

        // Act
        moveSaasInvoice($id, $to);

        // Assert
        expect(DB::table('saas_invoices')->where('id', $id)->value('status'))->toBe($to);
    })->with([
        ['draft', 'issued'], ['draft', 'void'], ['issued', 'overdue'], ['issued', 'void'], ['overdue', 'void'],
    ]);

    it('never leaves void or goes back to draft', function (string $from, string $to) {
        // Arrange
        $id = TestRecords::saasInvoice(['status' => $from]);

        // Act & Assert
        expect(fn () => moveSaasInvoice($id, $to))->toThrow(QueryException::class, "Status transition {$from} -> {$to} is not allowed");
    })->with([
        ['void', 'issued'], ['void', 'paid'], ['void', 'overdue'], ['issued', 'draft'], ['overdue', 'draft'], ['draft', 'paid'],
    ]);

    it('is not issued for a subscription that has ended', function (string $status) {
        // Arrange
        $subscriptionId = TestRecords::buildingSubscription(['status' => $status]);

        // Act & Assert
        expect(fn () => TestRecords::saasInvoice(['building_subscription_id' => $subscriptionId]))
            ->toThrow(QueryException::class, "building_subscriptions {$subscriptionId} is {$status}");
    })->with(['cancelled', 'expired']);

    it('is issued for a running subscription', function (string $status) {
        // Arrange
        $subscriptionId = TestRecords::buildingSubscription(['status' => $status]);

        // Act
        $id = TestRecords::saasInvoice(['building_subscription_id' => $subscriptionId]);

        // Assert
        expect(DB::table('saas_invoices')->where('id', $id)->value('building_subscription_id'))->toBe($subscriptionId);
    })->with(['trial', 'active', 'past_due', 'grace']);

    it('is billed in the currency of the plan', function () {
        // Arrange
        $subscriptionId = TestRecords::buildingSubscription([
            'plan_version_id' => TestRecords::activePlanVersion(null, '2026-01-01', overrides: ['currency' => 'USD']),
        ]);

        // Act
        $id = TestRecords::saasInvoice(['building_subscription_id' => $subscriptionId, 'currency' => 'USD']);

        // Assert
        expect(DB::table('saas_invoices')->where('id', $id)->value('currency'))->toBe('USD');
    });

    it('is not billed in another currency', function (Closure $write) {
        // Arrange
        $draftId = TestRecords::saasInvoice(['status' => 'draft']);

        // Act & Assert
        expect(fn () => $write($draftId))->toThrow(QueryException::class, 'but its subscription\'s plan is in BDT');
    })->with([
        'a new invoice' => [fn () => TestRecords::saasInvoice(['currency' => 'USD'])],
        'a draft changed' => [fn (int $draftId) => DB::table('saas_invoices')->where('id', $draftId)->update(['currency' => 'USD'])],
    ]);
});
