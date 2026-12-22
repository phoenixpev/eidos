<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

interface GoogleAccessTokenResolverContract
{
    /**
     * Resolve an OAuth 2.0 Bearer access token for reCAPTCHA Enterprise createAssessment calls.
     */
    public function token(): string;
}
