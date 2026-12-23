<?php

declare(strict_types=1);

namespace Eidos\Forms\Ai\Drivers;

use Eidos\Forms\Ai\Exceptions\AiCapabilityUnsupportedException;
use Eidos\Forms\Contracts\AiDriverContract;

final class NullAiDriver implements AiDriverContract
{
    /**
     * @return list<string>
     */
    public function capabilities(): array
    {
        return [];
    }

    public function classify(array $request): array
    {
        throw new AiCapabilityUnsupportedException('classify', 'null');
    }

    public function extract(array $request): array
    {
        throw new AiCapabilityUnsupportedException('extract', 'null');
    }

    public function scaffold(array $request): array
    {
        throw new AiCapabilityUnsupportedException('scaffold', 'null');
    }
}
