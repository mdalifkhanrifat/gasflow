<?php

namespace App\Actions\Portal;

use App\Models\Billing\Invoice;
use App\Services\Lifecycle\DatabaseContext;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Opens the bill of a link for whoever has it, signed in or not. The database
 * names the bill and its organization; the bill is read there as nobody, and
 * the context ends with the callback.
 */
final class OpenGuestLink
{
    public function __construct(private readonly DatabaseContext $context) {}

    /**
     * @template TResult
     *
     * @param  Closure(Invoice): TResult  $show
     * @return TResult|null null when no such link is open
     */
    public function handle(string $token, Closure $show): mixed
    {
        /** @var object{invoice_id: int, organization_id: int}|null $opened */
        $opened = DB::selectOne('select invoice_id, organization_id from open_guest_link(?)', [hash('sha256', $token)]);

        return $opened === null ? null : $this->context->temporarily(
            ['user_id' => null, 'organization_id' => $opened->organization_id],
            fn (): mixed => $show(Invoice::query()->with(['cycle', 'lines'])->findOrFail($opened->invoice_id)),
        );
    }
}
