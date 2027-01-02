<?php

namespace App\Services\Lifecycle\History;

/**
 * One change on the history page of an organization: the entry, and the
 * record it is about.
 */
final readonly class OrganizationHistoryEntry
{
    /**
     * @param  string  $entity  the table, which the page has a word for
     * @param  string|null  $name  null for a record the reader may not see
     * @param  list<array{column: string, old: mixed, new: mixed}>  $changes  what is worth telling; for a new record its main values
     */
    public function __construct(
        public HistoryEntry $entry,
        public string $entity,
        public ?string $name,
        public ?string $building,
        public array $changes,
    ) {}
}
