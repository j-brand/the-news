<?php

namespace App\Services\FullText;

use GrabySiteConfig\SiteConfig\Files;

/**
 * Finds the site config for a URL: `host.txt`, then `.parent-domain.txt`
 * wildcards, always merged with the generic `global.txt`.
 */
class SiteConfigRepository
{
    /** @var array<string, SiteConfig> parsed configs by file name */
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

    private function load(string $file): ?SiteConfig
    {
        if (array_key_exists($file, $this->parsed)) {
            return $this->parsed[$file];
        }

        $path = $this->directory().'/'.$file;

        if (str_contains($file, '/') || ! is_file($path)) {
            return null;
        }

        return $this->parsed[$file] = $this->parser->parse((string) file_get_contents($path));
    }

    private function directory(): string
    {
        // Files.php lives in src/, the configs one level up.
        return $this->directory ??= dirname((string) (new \ReflectionClass(Files::class))->getFileName(), 2);
    }
}
