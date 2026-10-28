<?php

namespace App\Services\Search;

/**
 * Optional limits of a search: one feed, one folder, the last N days.
 */
final readonly class SearchFilters
{
    public function __construct(
        public ?int $feedId = null,
        public ?int $folderId = null,
        public ?int $maxAgeDays = null,
    ) {}
}
