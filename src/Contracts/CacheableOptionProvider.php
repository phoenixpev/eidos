<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\DataProviders\OptionQuery;
use Eidos\Forms\Enums\CacheVisibility;

/**
 * Optional companion interface for option providers declaring HTTP cacheability metadata.
 */
interface CacheableOptionProvider
{
    public function cacheVisibility(): CacheVisibility;

    /**
     * Cache lifetime in seconds; 0 means always revalidate.
     */
    public function maxAge(): int;

    /**
     * Cheap version stamp (e.g. max updated_at) for conditional requests; null hashes the response body.
     */
    public function etag(OptionQuery $query): ?string;
}
