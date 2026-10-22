<?php

namespace Tests\Support;

use App\Services\Http\HostResolver;

final class StaticHostResolver implements HostResolver
{
    /**
     * @param  array<string, list<string>>  $map  host => IPs; unknown hosts get the default
     * @param  list<string>  $default
     */
    public function __construct(
        private array $map = [],
        private array $default = ['93.184.216.34'],
    ) {}

    public function resolve(string $host): array
    {
        return $this->map[$host] ?? $this->default;
    }
}
