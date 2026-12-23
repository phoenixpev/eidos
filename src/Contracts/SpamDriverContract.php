<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Drivers\Spam\SpamVerificationResult;
use Illuminate\Http\Request;

/**
 * @deprecated Use {@see BotDetectorContract} (E04) instead.
 *             Retained for full backwards compatibility with legacy spam drivers.
 */
interface SpamDriverContract
{
    public function name(): string;

    /**
     * @param  array<string, mixed>  $config
     */
    public function verify(Request $request, array $config = []): SpamVerificationResult;

    /**
     * Return client-safe configuration for the spam driver. MUST NEVER return secret keys.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public function clientPayload(string $formKey, array $config = []): array;
}
