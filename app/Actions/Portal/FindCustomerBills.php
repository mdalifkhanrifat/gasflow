<?php

namespace App\Actions\Portal;

use App\Models\Billing\Invoice;
use App\Models\Buildings\Building;
use App\Models\Tariffs\TariffVersion;
use App\Services\Lifecycle\DatabaseContext;
use App\Services\Payments\CustomerAccount;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * What a customer owes, was billed and paid, and what the gas cost since
 * their first bill, for whoever knows the meter number and the mobile number
 * of that customer. The database names the accounts; each is read as nobody
 * in the organization that bills it. Five wrong tries of a meter or a mobile
 * number close that number for a quarter of an hour.
 *
 * @phpstan-type BillAccount array{building: Building, account: array{currency: string, billed: numeric-string, credited: numeric-string, paid: numeric-string, balance: numeric-string, entries: list<array<string, string|null>>, ...}, bills: Collection<int, Invoice>, rates: Collection<int, TariffVersion>}
 */
final class FindCustomerBills
{
    public const int WRONG_TRIES = 5;

    private const int CLOSED_SECONDS = 900;

    /** The latest bills shown with their lines: two years of months. */
    private const int BILLS = 24;

    public function __construct(private readonly DatabaseContext $context, private readonly CustomerAccount $accounts) {}

    /**
     * @template TResult
     *
     * @param  Closure(BillAccount): TResult  $show  called while the account may be read
     * @return non-empty-list<TResult> one for each organization that billed the customer
     */
    public function handle(string $meterNumber, string $phone, Closure $show): array
    {
        $tries = ['find-bills:meter:'.hash('sha256', mb_strtoupper($meterNumber)), 'find-bills:phone:'.hash('sha256', $phone)];
        foreach ($tries as $key) {
            abort_if(RateLimiter::tooManyAttempts($key, self::WRONG_TRIES), 429, headers: ['Retry-After' => (string) RateLimiter::availableIn($key)]);
        }

        /** @var list<object{customer_id: int, building_id: int, organization_id: int}> $found */
        $found = DB::select('select customer_id, building_id, organization_id from customer_bill_accounts(?, ?)', [$meterNumber, $phone]);
        $shown = [];
        foreach ($found as $account) {
            $this->context->temporarily(['user_id' => null, 'organization_id' => $account->organization_id], function () use ($account, $show, &$shown): void {
                $read = $this->account($account->building_id, $account->customer_id, $account->organization_id);
                if ($read !== null) {
                    $shown[] = $show($read);
                }
            });
        }

        if ($shown === []) {
            array_map(fn (string $key) => RateLimiter::hit($key, self::CLOSED_SECONDS), $tries);

            throw ValidationException::withMessages(['meter_number' => __('billing.bills_not_found')]);
        }
        array_map(RateLimiter::clear(...), $tries);

        return $shown;
    }

    /** @return BillAccount|null null when the organization lost its access to the building, or its plan has no customer portal */
    private function account(int $buildingId, int $customerId, int $organizationId): ?array
    {
        $building = Building::query()->find($buildingId);
        if ($building === null || DB::scalar("select building_has_feature(?, 'portal.guest_magic_link')", [$buildingId]) !== true) {
            return null;
        }
        $account = $this->accounts->of($building, $customerId, $organizationId, collected: true);
        if ($account === null) {
            return null;
        }
        $bills = Invoice::query()->billedBy($building, $organizationId)->where('customer_id', $customerId)
            ->whereNotIn('status', CustomerAccount::NOT_BILLED)->with(['cycle', 'lines'])->orderByDesc('issued_at')->orderByDesc('id')->get();
        $since = $bills->min(fn (Invoice $bill): string => $bill->cycle->starts_on->toDateString());

        return [
            'building' => $building,
            'account' => $account,
            'bills' => $bills->take(self::BILLS),
            'rates' => $since === null ? new Collection : $building->tariffVersions()->ofVendor($organizationId)->where('tariff_code', TariffVersion::CODE)
                ->pricedBetween($since, today($building->timezone)->toDateString())->orderByDesc('effective_from')->get(),
        ];
    }
}
