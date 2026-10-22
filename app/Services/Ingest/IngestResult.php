<?php

namespace App\Services\Ingest;

final readonly class IngestResult
{
    /**
     * @param  list<int>  $newEntryIds
     */
    public function __construct(
        public array $newEntryIds = [],
        public int $updated = 0,
    ) {}

    public function newCount(): int
    {
        return count($this->newEntryIds);
    }
}
