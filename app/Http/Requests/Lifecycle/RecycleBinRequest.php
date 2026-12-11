<?php

namespace App\Http\Requests\Lifecycle;

use App\Models\User;
use App\Services\Lifecycle\RecycleBin\RecycleBin;
use Illuminate\Database\RecordNotFoundException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Opens the recycle bin (recycle_bin.view, D78). A table the user may not
 * open answers 404, as if it were not part of the bin.
 */
class RecycleBinRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can($this->permission()) ?? false;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', Rule::in([10, 25, 50, 100])],
        ];
    }

    /**
     * The table in the route, if the user may open it.
     *
     * @throws RecordNotFoundException
     */
    public function entity(): string
    {
        $entity = (string) $this->route('entity');
        /** @var User $user */
        $user = $this->user();

        if (! in_array($entity, app(RecycleBin::class)->visibleTo($user), true)) {
            throw new RecordNotFoundException("[{$entity}] is not part of the recycle bin.");
        }

        return $entity;
    }

    protected function permission(): string
    {
        return 'recycle_bin.view';
    }
}
