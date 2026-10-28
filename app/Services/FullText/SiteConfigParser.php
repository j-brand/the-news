<?php

namespace App\Services\FullText;

/**
 * Parses the line-based site config format: `directive: value`, with
 * `replace_string(find): replace` and `http_header(name): value` variants,
 * and `find_string:` / `replace_string:` pairs. `#` starts a comment.
 */
class SiteConfigParser
{
    public function parse(string $text): SiteConfig
    {
        $config = new SiteConfig;
        $pendingFind = [];

        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if (preg_match('/^([a-z_]+)(?:\((.*)\))?:\s?(.*)$/', $line, $m) !== 1) {
                continue;
            }

            [, $directive, $argument, $value] = $m;
            $value = trim($value);

            match ($directive) {
                'body' => $config->body[] = $value,
                'strip' => $config->strip[] = $value,
                'strip_id_or_class' => $config->stripIdOrClass[] = trim($value, '\'" '),
                'strip_image_src' => $config->stripImageSrc[] = $value,
                'single_page_link' => $config->singlePageLink[] = $value,
                'next_page_link' => $config->nextPageLink[] = $value,
                'autodetect_on_failure' => $config->autodetectOnFailure = $value !== 'no',
                'http_header' => $argument !== '' ? $config->httpHeaders[$argument] = $value : null,
                'find_string' => $pendingFind[] = $value,
                'replace_string' => $argument !== ''
                    ? $config->replacements[] = [$argument, $value]
                    : $this->pairWithFind($config, $pendingFind, $value),
                default => null,
            };
        }

        return $config;
    }

    /**
     * @param  list<string>  $pendingFind
     */
    private function pairWithFind(SiteConfig $config, array &$pendingFind, string $replace): void
    {
        $find = array_shift($pendingFind);

        if ($find !== null && $find !== '') {
            $config->replacements[] = [$find, $replace];
        }
    }
}
