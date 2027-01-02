<?php

namespace App\Http\Requests\Notifications;

use App\Http\Requests\TableRequest;

/**
 * The messages to the customers of a building (billing.view there, checked
 * by the controller), newest first.
 */
class CustomerMessageTableRequest extends TableRequest
{
    protected array $sortable = ['created_at' => 'created_at', 'status' => 'status'];

    protected ?string $defaultSort = '-created_at';

    protected array $filterable = ['status' => 'status', 'channel' => 'channel', 'event' => 'event_code'];

    protected array $searchable = ['message'];
}
