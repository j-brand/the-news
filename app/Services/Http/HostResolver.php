<?php

namespace App\Services\Http;

interface HostResolver
{
    /**
     * @return list<string> IPv4/IPv6 addresses of the host (empty if unresolvable)
     */
    public function resolve(string $host): array;
}
