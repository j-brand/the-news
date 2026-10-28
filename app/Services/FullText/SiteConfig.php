<?php

namespace App\Services\FullText;

/**
 * Extraction rules for one site, in the format of the FiveFilters / graby
 * site configs (j0k3r/graby-site-config). Only the directives the extractor
 * uses are kept; login, tests and metadata rules are ignored.
 */
final class SiteConfig
{
    /**
     * @param  list<string>  $body  XPath of the article body, tried in order
     * @param  list<string>  $strip  XPath of elements (or attributes) to remove
     * @param  list<string>  $stripIdOrClass  substrings of id/class of elements to remove
     * @param  list<string>  $stripImageSrc  substrings of image sources to remove
     * @param  list<array{0: string, 1: string}>  $replacements  find/replace on the raw HTML
     * @param  array<string, string>  $httpHeaders
     * @param  list<string>  $singlePageLink  XPath of a link to an all-on-one-page version
     * @param  list<string>  $nextPageLink  XPath of a link to the next page
     */
    public function __construct(
        public array $body = [],
        public array $strip = [],
        public array $stripIdOrClass = [],
        public array $stripImageSrc = [],
        public array $replacements = [],
        public array $httpHeaders = [],
        public array $singlePageLink = [],
        public array $nextPageLink = [],
        public bool $autodetectOnFailure = true,
    ) {}

    /**
     * Site rules first, then the generic ones (global.txt).
     */
    public function mergedWith(self $global): self
    {
        return new self(
            body: $this->body,
            strip: [...$this->strip, ...$global->strip],
            stripIdOrClass: [...$this->stripIdOrClass, ...$global->stripIdOrClass],
            stripImageSrc: [...$this->stripImageSrc, ...$global->stripImageSrc],
            replacements: [...$this->replacements, ...$global->replacements],
            httpHeaders: $this->httpHeaders,
            singlePageLink: $this->singlePageLink,
            nextPageLink: $this->nextPageLink,
            autodetectOnFailure: $this->autodetectOnFailure,
        );
    }
}
