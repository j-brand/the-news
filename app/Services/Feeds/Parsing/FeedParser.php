<?php

namespace App\Services\Feeds\Parsing;

interface FeedParser
{
    /**
     * Parse a feed document (RSS, Atom, RDF or JSON Feed).
     *
     * @param  string  $url  the URL the document was fetched from, used to resolve relative links
     *
     * @throws FeedParseException
     */
    public function parse(string $body, string $url): ParsedFeed;

    /**
     * Cheap check whether the body looks like a feed this parser understands.
     */
    public function looksLikeFeed(string $body): bool;
}
