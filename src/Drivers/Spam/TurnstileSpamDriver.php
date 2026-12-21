<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Spam;

final class TurnstileSpamDriver extends AbstractSiteVerifySpamDriver
{
    private const DEFAULT_ENDPOINT = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    private const TOKEN_FIELD = 'cf-turnstile-response';

    public function name(): string
    {
        return 'turnstile';
    }

    protected function defaultEndpoint(): string
    {
        return self::DEFAULT_ENDPOINT;
    }

    protected function tokenField(): string
    {
        return self::TOKEN_FIELD;
    }
}
