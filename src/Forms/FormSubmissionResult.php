<?php

declare(strict_types=1);

namespace Eidos\Forms\Forms;

use Eidos\Forms\DataProviders\OptionItem;
use Eidos\Forms\Enums\PostSubmitBehavior;

final readonly class FormSubmissionResult
{
    private const MAX_URL_LENGTH = 2048;

    /**
     * @param  array<string, mixed>|null  $initialValues
     * @param  list<string>  $reloadOnly
     * @param  array<string, list<string>>  $warnings
     * @param  array<string, string>  $positive
     * @param  array<string, string>  $info
     * @param  array<string, mixed>|null  $receipt
     */
    public function __construct(
        public PostSubmitBehavior $postSubmit,
        public mixed $response = null,
        public ?array $initialValues = null,
        public ?string $contextToken = null,
        public ?string $message = null,
        public array $reloadOnly = [],
        public ?OptionItem $createdOption = null,
        public array $warnings = [],
        public array $positive = [],
        public array $info = [],
        public ?array $receipt = null,
    ) {}

    public static function redirect(mixed $response, ?string $message = null): self
    {
        return new self(
            postSubmit: PostSubmitBehavior::Redirect,
            response: $response,
            message: $message,
        );
    }

    /**
     * @param  array<string, mixed>|null  $initialValues
     */
    public static function stayAndRehydrate(
        ?array $initialValues = null,
        ?string $contextToken = null,
        ?string $message = null,
        mixed $response = null,
    ): self {
        return new self(
            postSubmit: PostSubmitBehavior::StayAndRehydrate,
            response: $response,
            initialValues: $initialValues,
            contextToken: $contextToken,
            message: $message,
        );
    }

    /**
     * @param  array<string, mixed>|null  $initialValues
     */
    public static function resetAndStay(
        ?array $initialValues = null,
        ?string $contextToken = null,
        ?string $message = null,
        mixed $response = null,
    ): self {
        return new self(
            postSubmit: PostSubmitBehavior::ResetAndStay,
            response: $response,
            initialValues: $initialValues,
            contextToken: $contextToken,
            message: $message,
        );
    }

    /**
     * @param  list<string>  $reloadOnly
     * @param  array<string, mixed>|null  $initialValues
     */
    public static function closeAndRefreshParent(
        array $reloadOnly = [],
        ?string $message = null,
        ?array $initialValues = null,
        ?string $contextToken = null,
        mixed $response = null,
    ): self {
        return new self(
            postSubmit: PostSubmitBehavior::CloseAndRefreshParent,
            response: $response,
            initialValues: $initialValues,
            contextToken: $contextToken,
            message: $message,
            reloadOnly: $reloadOnly,
        );
    }

    /**
     * @param  list<string>  $reloadOnly
     */
    public static function createdOption(
        OptionItem $option,
        ?string $message = null,
        array $reloadOnly = [],
        mixed $response = null,
    ): self {
        return new self(
            postSubmit: PostSubmitBehavior::CloseAndRefreshParent,
            response: $response,
            message: $message,
            reloadOnly: $reloadOnly,
            createdOption: $option,
        );
    }

    /**
     * @param  array<string, mixed>  $receipt
     */
    public static function showReceipt(
        array $receipt = [],
        ?string $message = null,
        ?string $contextToken = null,
        mixed $response = null,
    ): self {
        return new self(
            postSubmit: PostSubmitBehavior::ShowReceipt,
            response: $response,
            contextToken: $contextToken,
            message: $message,
            receipt: self::sanitizeReceipt($receipt),
        );
    }

    /**
     * Return a quiz result view using the existing 11th `$receipt` parameter to preserve constructor BC.
     *
     * @param  array<string, mixed>  $quizResult
     */
    public static function showQuizResult(
        array $quizResult,
        ?string $message = null,
        ?string $contextToken = null,
        mixed $response = null,
    ): self {
        return new self(
            postSubmit: PostSubmitBehavior::ShowQuizResult,
            response: $response,
            contextToken: $contextToken,
            message: $message,
            receipt: ['quizResult' => $quizResult],
        );
    }

    /**
     * Sanitize receipt statusEndpoint and action URLs to allow only safe targets.
     *
     * @param  array<string, mixed>  $receipt
     * @return array<string, mixed>
     */
    public static function sanitizeReceipt(array $receipt): array
    {
        if (array_key_exists('statusEndpoint', $receipt) && $receipt['statusEndpoint'] !== null) {
            $sanitizedStatusEndpoint = is_string($receipt['statusEndpoint'])
                ? self::sanitizeRelativePath($receipt['statusEndpoint'])
                : null;

            if ($sanitizedStatusEndpoint === null) {
                unset($receipt['statusEndpoint']);
            } else {
                $receipt['statusEndpoint'] = $sanitizedStatusEndpoint;
            }
        }

        if (! isset($receipt['actions']) || ! is_array($receipt['actions'])) {
            return $receipt;
        }

        $sanitizedActions = [];
        foreach ($receipt['actions'] as $action) {
            if (! is_array($action)) {
                continue;
            }

            $url = $action['url'] ?? null;
            if (! is_string($url)) {
                continue;
            }

            $sanitizedUrl = self::sanitizeActionUrl($url);
            if ($sanitizedUrl === null) {
                continue;
            }

            $action['url'] = $sanitizedUrl;
            $sanitizedActions[] = $action;
        }

        $receipt['actions'] = $sanitizedActions;

        return $receipt;
    }

    /**
     * @return array{
     *     formId: string,
     *     postSubmit: string,
     *     initialValues: array<string, mixed>|\stdClass|null,
     *     contextToken: string|null,
     *     message: string|null,
     *     reloadOnly: list<string>,
     *     createdOption: array{
     *         value: string|int,
     *         label: string,
     *         description?: string,
     *         group?: string,
     *         disabled?: bool,
     *         meta?: array<string, mixed>,
     *     }|null,
     *     receipt: array<string, mixed>|null,
     *     warnings?: array<string, list<string>>,
     *     positive?: array<string, string>,
     *     info?: array<string, string>,
     * }
     */
    public function toFlashPayload(string $formId): array
    {
        $payload = [
            'formId' => $formId,
            'postSubmit' => $this->postSubmit->value,
            'initialValues' => $this->initialValues === [] ? new \stdClass : $this->initialValues,
            'contextToken' => $this->contextToken,
            'message' => $this->message,
            'reloadOnly' => $this->reloadOnly,
            'createdOption' => $this->createdOption?->toArray(),
            'receipt' => $this->receipt !== null ? self::sanitizeReceipt($this->receipt) : null,
        ];

        if ($this->warnings !== []) {
            $payload['warnings'] = $this->warnings;
        }

        if ($this->positive !== []) {
            $payload['positive'] = $this->positive;
        }

        if ($this->info !== []) {
            $payload['info'] = $this->info;
        }

        return $payload;
    }

    private static function sanitizeRelativePath(string $url): ?string
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $url) === 1) {
            return null;
        }

        $trimmed = trim($url);
        if (
            $trimmed === ''
            || strlen($trimmed) > self::MAX_URL_LENGTH
            || str_contains($trimmed, '\\')
            || ! str_starts_with($trimmed, '/')
            || str_starts_with($trimmed, '//')
        ) {
            return null;
        }

        return $trimmed;
    }

    private static function sanitizeActionUrl(string $url): ?string
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $url) === 1) {
            return null;
        }

        $trimmed = trim($url);
        if (
            $trimmed === ''
            || strlen($trimmed) > self::MAX_URL_LENGTH
            || str_contains($trimmed, '\\')
        ) {
            return null;
        }

        if (str_starts_with($trimmed, '/')) {
            return str_starts_with($trimmed, '//') ? null : $trimmed;
        }

        $schemeSeparator = strpos($trimmed, '://');
        if ($schemeSeparator === false) {
            return null;
        }

        $authorityStart = $schemeSeparator + 3;
        $authorityEnd = strcspn($trimmed, '/?#', $authorityStart);
        $authority = substr($trimmed, $authorityStart, $authorityEnd);
        if (
            $authority === ''
            || str_contains($authority, '@')
            || preg_match('/\s/', $authority) === 1
        ) {
            return null;
        }

        $parts = parse_url($trimmed);
        if (
            ! is_array($parts)
            || ! isset($parts['host'])
            || $parts['host'] === ''
            || isset($parts['user'])
            || isset($parts['pass'])
        ) {
            return null;
        }

        $scheme = $parts['scheme'] ?? null;
        if (! is_string($scheme)) {
            return null;
        }

        $lowerScheme = strtolower($scheme);
        if ($lowerScheme !== 'http' && $lowerScheme !== 'https') {
            return null;
        }

        return filter_var($trimmed, FILTER_VALIDATE_URL) !== false ? $trimmed : null;
    }
}
