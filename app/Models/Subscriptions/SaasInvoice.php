<?php

namespace App\Models\Subscriptions;

use App\Models\Concerns\HasLifecycle;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The platform's invoice to a building's subscription (design 01 §10,
 * V7.37): fixed once issued, in its plan's currency, its status kept true
 * to its succeeded payments by the database (saas_invoice_balance()). Read
 * by the platform (platform.subscription.view) and by the building's owner
 * (subscription.view), written only by the platform.
 *
 * @property int $id
 * @property int $building_subscription_id
 * @property string $invoice_no
 * @property string $currency
 * @property string $subtotal
 * @property string $tax_total
 * @property string $total
 * @property string $status draft / issued / partially_paid / paid / overdue / void
 * @property Carbon $issued_at
 * @property Carbon|null $due_at
 * @property Carbon $created_at
 * @property bool $is_deleted
 * @property string|null $paid_amount listings only: the succeeded payments
 * @property string|null $due_amount listings only: what the invoice still owes
 * @property string|null $subscription_status
 * @property int|null $plan_version_id
 * @property string|null $building_public_id
 * @property string|null $building_code
 * @property string|null $building_name
 * @property bool|null $building_is_deleted
 * @property string|null $organization_public_id forPlatform() only
 * @property string|null $organization_code
 * @property string|null $organization_name
 */
class SaasInvoice extends Model
{
    use HasLifecycle;

    /** The statuses that still take payments (V7.37). */
    public const array OPEN_STATUSES = ['issued', 'partially_paid', 'overdue'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'issued_at' => 'datetime',
            'due_at' => 'datetime',
            'created_at' => 'datetime',
            'building_is_deleted' => 'boolean',
        ];
    }

    /** @return BelongsTo<BuildingSubscription, $this> */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(BuildingSubscription::class, 'building_subscription_id');
    }

    /** @return BelongsTo<PlanVersion, $this> listings only (plan_version_id) */
    public function planVersion(): BelongsTo
    {
        return $this->belongsTo(PlanVersion::class);
    }

    /** @return HasMany<SaasPayment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(SaasPayment::class);
    }

    /**
     * Every SaaS invoice on the platform (platform.subscription.view), with
     * its building and owner named by the integrity lookup
     * platform_subscription_buildings() (D77). Invoices stay under their
     * row-level security.
     *
     * @return Builder<self>
     */
    public static function forPlatform(): Builder
    {
        return self::listing(
            DB::raw('platform_subscription_buildings() as subscription_buildings'),
            'subscription_buildings.building_id',
            ['subscription_buildings.organization_public_id', 'subscription_buildings.organization_code', 'subscription_buildings.organization_name'],
        );
    }

    /**
     * One invoice as the platform's listing gives it, with its payments, or
     * a 404 when the platform cannot see it.
     */
    public static function listedForPlatform(int $id): self
    {
        return self::forPlatform()->whereKey($id)->firstOrFail()->withPayments();
    }

    /**
     * Loads the invoice's payments, oldest first.
     */
    public function withPayments(): self
    {
        return $this->load(['payments' => fn (HasMany $payments) => $payments->live()->orderBy('created_at')->orderBy('id')]);
    }

    /**
     * The invoices of the buildings the organization owns (not those it is
     * granted), for its holder of subscription.view.
     *
     * @return Builder<self>
     */
    public static function ofOrganization(int $organizationId): Builder
    {
        return self::listing('buildings as subscription_buildings', 'subscription_buildings.id')
            ->where('subscription_buildings.tenant_organization_id', $organizationId);
    }

    /**
     * Invoices joined to their subscription, building (as
     * subscription_buildings), plan (plan_versions, saas_plans) and balance
     * (saas_invoice_balance(), as invoice_balance; a void invoice owes
     * nothing), so a listing can search, filter and sort on them.
     *
     * @param  list<string>  $extraColumns
     * @return Builder<self>
     */
    private static function listing(mixed $buildings, string $buildingKey, array $extraColumns = []): Builder
    {
        return self::query()
            ->live()
            ->join('building_subscriptions', 'building_subscriptions.id', '=', 'saas_invoices.building_subscription_id')
            ->join($buildings, fn (JoinClause $join) => $join->on($buildingKey, '=', 'building_subscriptions.building_id'))
            ->join('plan_versions', 'plan_versions.id', '=', 'building_subscriptions.plan_version_id')
            ->join('saas_plans', 'saas_plans.id', '=', 'plan_versions.saas_plan_id')
            ->crossJoin(DB::raw("lateral (select paid, case when saas_invoices.status = 'void' then 0.00 else due end as due from saas_invoice_balance(saas_invoices.id)) as invoice_balance"))
            ->select([
                'saas_invoices.*',
                'invoice_balance.paid as paid_amount',
                'invoice_balance.due as due_amount',
                'building_subscriptions.status as subscription_status',
                'building_subscriptions.plan_version_id',
                'subscription_buildings.public_id as building_public_id',
                'subscription_buildings.code as building_code',
                'subscription_buildings.name as building_name',
                'subscription_buildings.is_deleted as building_is_deleted',
                ...$extraColumns,
            ])
            ->with('planVersion.plan');
    }

    /**
     * The listing's number of invoices per status and, per currency, what
     * the open ones still owe.
     *
     * @param  Builder<self>  $listing
     * @return array{statuses: object, outstanding: object}
     */
    public static function summaryOf(Builder $listing): array
    {
        $rows = (clone $listing)->toBase()->reorder()->select([])
            ->selectRaw('saas_invoices.status, saas_invoices.currency, count(*) as invoices, sum(invoice_balance.due) as due')
            ->groupBy('saas_invoices.status', 'saas_invoices.currency')
            ->orderBy('saas_invoices.status')
            ->orderBy('saas_invoices.currency')
            ->get();

        $statuses = [];
        $outstanding = [];
        foreach ($rows as $row) {
            $statuses[$row->status] = ($statuses[$row->status] ?? 0) + (int) $row->invoices;
            if (in_array($row->status, self::OPEN_STATUSES, true)) {
                /** @var numeric-string $due NUMERIC(14,2) from PostgreSQL */
                $due = (string) $row->due;
                $outstanding[$row->currency] = bcadd($outstanding[$row->currency] ?? '0', $due, 2);
            }
        }
        ksort($outstanding);

        return ['statuses' => (object) $statuses, 'outstanding' => (object) $outstanding];
    }
}
