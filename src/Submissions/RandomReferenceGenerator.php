<?php

declare(strict_types=1);

namespace Eidos\Forms\Submissions;

use Eidos\Forms\Contracts\ReferenceGeneratorContract;

final readonly class RandomReferenceGenerator implements ReferenceGeneratorContract
{
    /**
     * Crockford Base32 alphabet excluding I, L, O, and U.
     */
    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    private const ALPHABET_MAX_INDEX = 31;

    private const MAX_PREFIX_LENGTH = 22;

    public function generate(ReferenceContext $context): string
    {
        $prefix = $this->normalizePrefix($context->prefix);

        return "{$prefix}-{$this->randomBlock()}-{$this->randomBlock()}";
    }

    private function normalizePrefix(string $rawPrefix): string
    {
        $cleaned = preg_replace('/[^A-Z0-9_-]+/', '', strtoupper(trim($rawPrefix)));
        if (! is_string($cleaned) || $cleaned === '') {
            return 'FB';
        }

        return substr($cleaned, 0, self::MAX_PREFIX_LENGTH);
    }

    private function randomBlock(): string
    {
        $block = '';
        for ($i = 0; $i < 4; $i++) {
            $block .= self::ALPHABET[random_int(0, self::ALPHABET_MAX_INDEX)];
        }

        return $block;
    }
}
