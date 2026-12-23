<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

interface PiiRedactorContract
{
    /**
     * Redact structured PII patterns from free text before sending it to an AI driver.
     *
     * @param  list<string>  $categories
     */
    public function redact(string $text, array $categories = []): string;
}
