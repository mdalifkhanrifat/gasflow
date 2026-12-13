<?php

namespace App\Http\Requests\Lifecycle;

use App\Models\Subscriptions\BuildingSubscription;
use App\Models\Subscriptions\PlanVersion;
use App\Models\Subscriptions\SaasInvoice;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\RecordNotFoundException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Opens the history of a record (D78-3) the user may read: its model policy's
 * "view" decides. A record out of reach answers 404, the same as an unknown one.
 */
class RecordHistoryRequest extends FormRequest
{
    /**
     * The records with a history, by their name in the URL. A new one is a
     * line here and a "view" in its policy.
     *
     * @var array<string, class-string<Model>>
     */
    public const array TYPES = [
        'plan-version' => PlanVersion::class,
        'saas-invoice' => SaasInvoice::class,
        'subscription' => BuildingSubscription::class,
    ];

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', Rule::in([10, 25, 50, 100])],
        ];
    }

    /**
     * The record in the route, if the user may read it.
     *
     * @throws RecordNotFoundException
     */
    public function record(): Model
    {
        $type = (string) $this->route('type');
        $key = (int) $this->route('record');
        $model = self::TYPES[$type] ?? null;
        $record = $model === null ? null : $model::query()->where('is_deleted', false)->find($key);

        if ($record === null || ! ($this->user()?->can('view', $record) ?? false)) {
            throw new RecordNotFoundException("No {$type} [{$key}] to show the history of.");
        }

        return $record;
    }
}
