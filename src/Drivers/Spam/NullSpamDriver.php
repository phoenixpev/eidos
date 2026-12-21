<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Spam;

use Eidos\Forms\Contracts\SpamDriverContract;
use Illuminate\Http\Request;

final class NullSpamDriver implements SpamDriverContract
{
    public function name(): string
    {
        return 'null';
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public function verify(Request $request, array $config = []): SpamVerificationResult
    {
        return SpamVerificationResult::pass($this->name());
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public function clientPayload(string $formKey, array $config = []): array
    {
        return [];
    }
}
