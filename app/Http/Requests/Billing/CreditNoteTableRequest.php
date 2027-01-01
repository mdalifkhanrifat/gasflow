<?php

namespace App\Http\Requests\Billing;

use App\Http\Requests\TableRequest;

/**
 * The credit notes of a building (billing.view there, checked by the
 * controller), newest first; found by number, which holds the invoice's.
 */
class CreditNoteTableRequest extends TableRequest
{
    protected array $sortable = ['created_at' => 'created_at', 'amount' => 'amount', 'status' => 'status'];

    protected ?string $defaultSort = '-created_at';

    protected array $filterable = ['status' => 'status'];

    protected array $searchable = ['credit_note_no'];
}
