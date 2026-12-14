<?php

namespace App\Services\FullText;

use GrabySiteConfig\SiteConfig\Files;

/**
 * Finds the site config for a URL: `host.txt`, then `.parent-domain.txt`
 * wildcards, always merged with the generic `global.txt`. Files of the same
 * name in resources/site-config add rules to the upstream ones from
 * j0k3r/graby-site-config.
 */
class SiteConfigRepository
{
    /** @var array<string, SiteConfig|null> parsed configs by file name, null when there is none */
    private array $parsed = [];

    private ?string $directory = null;

    public function __construct(private readonly SiteConfigParser $parser) {}

    public function forUrl(string $url): SiteConfig
    {
        $global = $this->load('global.txt') ?? new SiteConfig;
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        foreach ($this->candidates($host) as $file) {
            if (($config = $this->load($file)) !== null) {
                return $config->mergedWith($global);
            }
        }

        return $global;
    }

    /**
     * www.blog.example.com → blog.example.com.txt, .blog.example.com.txt, .example.com.txt
     *
     * @return list<string>
     */
    private function candidates(string $host): array
    {
        $host = (string) preg_replace('/^www\./', '', $host);
        $candidates = [$host.'.txt'];
        $parts = explode('.', $host);

        while (count($parts) >= 2) {
            $candidates[] = '.'.implode('.', $parts).'.txt';
            array_shift($parts);
        }

        return $candidates;
    }

    /**
     * The upstream file with our own additions from resources/site-config
     * appended (or our file alone), parsed as one config.
     */
    private function load(string $file): ?SiteConfig
    {
        if (array_key_exists($file, $this->parsed)) {
            return $this->parsed[$file];
        }

        if (str_contains($file, '/')) {
            return null;
        }

        $texts = [];

        foreach ([$this->directory(), resource_path('site-config')] as $directory) {
            if (is_file($path = $directory.'/'.$file)) {
                $texts[] = (string) file_get_contents($path);
            }
        }

        return $this->parsed[$file] = $texts !== [] ? $this->parser->parse(implode("\n", $texts)) : null;
    }

    private function directory(): string
    {
        // Files.php lives in src/, the configs one level up.
        return $this->directory ??= dirname((string) (new \ReflectionClass(Files::class))->getFileName(), 2);
    }
}
