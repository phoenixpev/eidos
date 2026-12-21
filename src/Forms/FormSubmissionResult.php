<?php

declare(strict_types=1);

namespace Eidos\Forms\Forms;

use Eidos\Forms\DataProviders\OptionItem;
use Eidos\Forms\Enums\PostSubmitBehavior;

final readonly class FormSubmissionResult
{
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
     * Sanitize receipt action URLs to allow only safe relative (`/…`, non-`//`), `http://`, or `https://` targets.
     *
     * @param  array<string, mixed>  $receipt
     * @return array<string, mixed>
     */
    public static function sanitizeReceipt(array $receipt): array
    {
        if (! isset($receipt['actions']) || ! is_array($receipt['actions'])) {
            return $receipt;
        }

        $sanitizedActions = [];
        foreach ($receipt['actions'] as $action) {
            if (! is_array($action)) {
                continue;
            }

            $url = $action['url'] ?? null;
            if (! is_string($url) || ! self::isSafeActionUrl($url)) {
                continue;
            }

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

    private static function isSafeActionUrl(string $url): bool
    {
        $trimmed = trim($url);
        if (
            $trimmed === ''
            || preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1
            || str_contains($trimmed, '\\')
        ) {
            return false;
        }

        if (str_starts_with($trimmed, '/')) {
            return ! str_starts_with($trimmed, '//');
        }

        $scheme = parse_url($trimmed, PHP_URL_SCHEME);
        if (! is_string($scheme)) {
            return false;
        }

        $lowerScheme = strtolower($scheme);
        if ($lowerScheme !== 'http' && $lowerScheme !== 'https') {
            return false;
        }

        return filter_var($trimmed, FILTER_VALIDATE_URL) !== false;
    }
}
