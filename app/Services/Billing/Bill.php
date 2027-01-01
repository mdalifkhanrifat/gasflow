<?php

namespace App\Services\Billing;

/**
 * One bill as MonthlyBills works it out: the columns of its invoice and of
 * its lines, exactly as the database keeps them, so a draft can be compared.
 */
final readonly class Bill
{
    /**
     * @param  array<string, int|string|null>  $invoice
     * @param  list<array<string, int|string|null>>  $lines
     */
    public function __construct(public array $invoice, public array $lines) {}

    /** The place it takes in its cycle, which only one invoice can hold. */
    public function place(): string
    {
        return $this->invoice['meter_occupancy_assignment_id'].'/'.$this->invoice['segment_no'];
    }
}
