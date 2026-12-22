<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

interface DnsResolverContract
{
    /**
     * Resolve all A and AAAA IP addresses for the given normalized hostname.
     *
     * @return list<string>
     */
    public function resolve(string $host): array;
}
