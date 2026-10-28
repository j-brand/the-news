<?php

namespace App\Services\FullText;

final readonly class ExtractedArticle
{
    /**
     * @param  string  $html  sanitized article HTML
     * @param  string|null  $title  page title (og:title or <title>)
     */
    public function __construct(
        public string $html,
        public ?string $title,
    ) {}
}
