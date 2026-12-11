<?php

namespace App\Http\Requests\Lifecycle;

/**
 * Brings a hidden row back (recycle_bin.restore) with a reason, which the
 * trails keep (D78-2). The database still checks the table's own rules.
 */
class RestoreHiddenRecordRequest extends RecycleBinRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:500'],
        ];
    }

    protected function permission(): string
    {
        return 'recycle_bin.restore';
    }
}
