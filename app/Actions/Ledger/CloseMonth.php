<?php

namespace App\Actions\Ledger;

use App\Models\Organizations\Organization;
use App\Services\Ledger\Books;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Closes a month of the books (ledger.close, checked by the request): the next
 * one, once it is over and nothing is missing. It is not opened again; what
 * comes later for it is written on the first open day. The database checks it
 * all again (V7.75, V7.76).
 */
final class CloseMonth
{
    public function __construct(private readonly Books $books) {}

    /** @throws ValidationException */
    public function handle(Organization $organization, string $month): void
    {
        DB::transaction(function () use ($organization, $month): void {
            // No other closing, and no posting, at the same time.
            DB::select("select pg_advisory_xact_lock(hashtextextended('ledger:' || ?::bigint, 0))", [$organization->id]);
            if ($month !== $this->books->closable($organization->id)) {
                throw ValidationException::withMessages(['month' => __('ledger.not_next')]);
            }
            if ($this->books->gaps($organization->id) > 0) {
                throw ValidationException::withMessages(['month' => __('ledger.incomplete')]);
            }
            DB::table('ledger_closings')->insert(['organization_id' => $organization->id, 'month' => Books::days($month)[0]]);
        });
    }
}
