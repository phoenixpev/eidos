<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Spam;

final class HcaptchaSpamDriver extends AbstractSiteVerifySpamDriver
{
    private const DEFAULT_ENDPOINT = 'https://api.hcaptcha.com/siteverify';

    private const TOKEN_FIELD = 'h-captcha-response';

    public function name(): string
    {
        return 'hcaptcha';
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
