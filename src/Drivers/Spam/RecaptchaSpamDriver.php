<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Spam;

final class RecaptchaSpamDriver extends AbstractSiteVerifySpamDriver
{
    private const DEFAULT_ENDPOINT = 'https://www.google.com/recaptcha/api/siteverify';

    private const TOKEN_FIELD = 'g-recaptcha-response';

    private const DEFAULT_MIN_SCORE = 0.5;

    private const DEFAULT_VERSION = 'v3';

    public function name(): string
    {
        return 'recaptcha';
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array{provider: string, siteKey: string, version: 'v2'|'v3', action?: string}
     */
    public function clientPayload(string $formKey, array $config = []): array
    {
        $effective = $this->mergeConfig($config);
        $siteKey = $effective['site_key'] ?? '';
        $version = $this->resolveVersion($effective['version'] ?? self::DEFAULT_VERSION);
        $action = $effective['action'] ?? null;

        $payload = [
            'provider' => $this->name(),
            'siteKey' => is_string($siteKey) ? $siteKey : '',
            'version' => $version,
        ];

        if (is_string($action) && $action !== '') {
            $payload['action'] = $action;
        }

        return $payload;
    }

    protected function defaultEndpoint(): string
    {
        return self::DEFAULT_ENDPOINT;
    }

    protected function tokenField(): string
    {
        return self::TOKEN_FIELD;
    }

    /**
     * @return array<string, string>
     */
    protected function keyAliases(): array
    {
        return [
            ...self::BASE_KEY_ALIASES,
            'minScore' => 'min_score',
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $effective
     */
    protected function evaluateProviderPayload(array $data, array $effective): SpamVerificationResult
    {
        $version = $this->resolveVersion($effective['version'] ?? self::DEFAULT_VERSION);
        $minScore = $this->resolveMinScore($effective['min_score'] ?? self::DEFAULT_MIN_SCORE);

        $rawScore = $data['score'] ?? null;
        $score = (is_int($rawScore) || is_float($rawScore)) && is_finite((float) $rawScore)
            ? (float) $rawScore
            : null;

        $expectedAction = $effective['action'] ?? null;
        if (is_string($expectedAction) && $expectedAction !== '') {
            $actualAction = $data['action'] ?? null;
            if (! is_string($actualAction) || ! hash_equals($expectedAction, $actualAction)) {
                return SpamVerificationResult::fail(
                    $this->name(),
                    'spam_action_mismatch',
                    self::FAILED_MESSAGE,
                    $score,
                );
            }
        }

        if ($version === 'v3') {
            if ($score === null) {
                return SpamVerificationResult::fail(
                    $this->name(),
                    'spam_score_missing',
                    self::FAILED_MESSAGE,
                );
            }

            if ($score < $minScore) {
                return SpamVerificationResult::fail(
                    $this->name(),
                    'spam_score_too_low',
                    self::FAILED_MESSAGE,
                    $score,
                );
            }
        }

        return SpamVerificationResult::pass($this->name(), $score);
    }

    /**
     * @return 'v2'|'v3'
     */
    private function resolveVersion(mixed $value): string
    {
        return $value === 'v2' ? 'v2' : 'v3';
    }

    private function resolveMinScore(mixed $value): float
    {
        if (is_int($value) || is_float($value) || is_numeric($value)) {
            $float = (float) $value;
            if (is_finite($float)) {
                return max(0.0, min(1.0, $float));
            }
        }

        return self::DEFAULT_MIN_SCORE;
    }
}
