<?php

namespace App\Models\Concerns;

use LogicException;

/**
 * A model read from a database lookup rather than a table (such as the
 * platform's organization directory): it is only listed, so saving or
 * deleting one is a programming error, refused before any SQL runs.
 */
trait IsReadOnly
{
    public static function bootIsReadOnly(): void
    {
        static::saving(function (): never {
            throw new LogicException(static::class.' is read-only.');
        });

        static::deleting(function (): never {
            throw new LogicException(static::class.' is read-only.');
        });
    }
}
