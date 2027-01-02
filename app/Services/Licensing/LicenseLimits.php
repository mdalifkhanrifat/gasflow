<?php

namespace App\Services\Licensing;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Validation\ValidationException;

/**
 * How many organizations, buildings, flats and users the license allows (design
 * 09 §3), over the whole installation. Only adding is refused: what is there
 * stays when a new license allows less.
 */
final readonly class LicenseLimits
{
    /** The field of the form that adds one, where the answer is shown. */
    private const array FIELDS = ['organizations' => 'name', 'buildings' => 'name', 'flats' => 'code', 'users' => 'email'];

    public function __construct(private LicenseState $state, private ConnectionInterface $connection) {}

    /**
     * @return array<value-of<License::LIMITS>, int>
     */
    public function usage(): array
    {
        $counts = (array) $this->connection->selectOne('select * from installation_usage()');

        return array_map(intval(...), array_intersect_key($counts, array_flip(License::LIMITS)));
    }

    /**
     * @param  value-of<License::LIMITS>  $kind
     *
     * @throws ValidationException
     */
    public function ensureRoomFor(string $kind): void
    {
        $limit = $this->state->check()->license?->limit($kind);

        if ($limit !== null && $this->usage()[$kind] >= $limit) {
            throw ValidationException::withMessages([self::FIELDS[$kind] => __("license.full.{$kind}", ['limit' => $limit])]);
        }
    }
}
