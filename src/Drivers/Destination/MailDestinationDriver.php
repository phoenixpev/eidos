<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Destination;

use Eidos\Forms\Contracts\DestinationDriverContract;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Mail\FormSubmissionSummaryMail;
use Eidos\Forms\Support\PathResolver;
use Eidos\Forms\Support\Redactor;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Mail\Factory as MailFactory;
use Illuminate\Mail\Mailable;
use Throwable;

final class MailDestinationDriver implements DestinationDriverContract
{
    /**
     * @param  array<string, mixed>  $defaults
     */
    public function __construct(
        private readonly ?MailFactory $mailer = null,
        private readonly array $defaults = [],
    ) {}

    /**
     * @param  array<string, mixed>  $config
     */
    public function deliver(
        AbstractForm $form,
        DestinationPayload $payload,
        array $config = [],
    ): DestinationResult {
        $effective = [...$this->defaults, ...$config];

        $to = $this->normalizeEmails($effective['to'] ?? null);
        if ($to === null || $to === []) {
            return DestinationResult::failure('mail', 'At least one valid recipient email address is required.');
        }

        $cc = $this->normalizeEmails($effective['cc'] ?? null);
        if ($cc === null) {
            return DestinationResult::failure('mail', 'Invalid cc email address.');
        }

        $bcc = $this->normalizeEmails($effective['bcc'] ?? null);
        if ($bcc === null) {
            return DestinationResult::failure('mail', 'Invalid bcc email address.');
        }

        $rawSubject = $effective['subject'] ?? null;
        $cleanedSubject = is_string($rawSubject) ? trim($this->stripHeaderBreaks($rawSubject)) : '';
        $hasExplicitSubject = $cleanedSubject !== '';
        $subject = $hasExplicitSubject
            ? $cleanedSubject
            : $this->stripHeaderBreaks("New submission: {$form->id()}");

        $includeSensitive = ($effective['include_sensitive'] ?? false) === true;
        $data = $payload->data;
        $changes = $payload->changes;
        $excludedFields = $payload->excludedFields;

        if (! $includeSensitive) {
            $redactedPaths = $form->getRedactedPaths();
            if ($redactedPaths !== []) {
                $data = Redactor::redact($data, $redactedPaths);
                $changes = $this->redactChanges($changes, $redactedPaths);
            }
        }

        $excludePaths = $this->normalizeStringList($effective['exclude'] ?? []);
        if ($excludePaths !== []) {
            $data = PathResolver::forgetAtPaths($data, $excludePaths);
            $changes = $this->forgetExcludedChanges($changes, $excludePaths);

            foreach ($excludePaths as $path) {
                if (! in_array($path, $excludedFields, true)) {
                    $excludedFields[] = $path;
                }
            }
        }

        $replyTo = null;
        if (array_key_exists('reply_to', $effective) && $effective['reply_to'] !== null && $effective['reply_to'] !== '') {
            $replyToList = $this->normalizeEmails($effective['reply_to']);
            if ($replyToList === null || count($replyToList) !== 1) {
                return DestinationResult::failure('mail', 'Invalid reply_to email address.');
            }

            $replyTo = $replyToList[0];
        } elseif (isset($effective['reply_to_field']) && is_string($effective['reply_to_field']) && $effective['reply_to_field'] !== '') {
            $candidate = PathResolver::get($data, $effective['reply_to_field']);
            if (is_string($candidate) && $this->isValidEmail($candidate)) {
                $replyTo = trim($candidate);
            }
        }

        $filteredPayload = new DestinationPayload(
            formId: $payload->formId,
            formClass: $payload->formClass,
            formVersion: $payload->formVersion,
            data: $data,
            changes: $changes,
            idempotencyKey: $payload->idempotencyKey,
            ownerKey: $payload->ownerKey,
            tenantId: $payload->tenantId,
            subjectType: $payload->subjectType,
            subjectId: $payload->subjectId,
            actionName: $payload->actionName,
            excludedFields: $excludedFields,
            meta: $payload->meta,
        );

        $mailable = $this->resolveMailable($effective['mailable'] ?? null, $form, $filteredPayload, $subject);
        if ($mailable === null) {
            return DestinationResult::failure('mail', 'Invalid custom mailable class.');
        }

        if ($hasExplicitSubject) {
            $mailable->subject($subject);
        }

        if ($replyTo !== null) {
            $mailable->replyTo($replyTo);
        }

        $mailerName = $effective['mailer'] ?? null;
        $resolvedMailerName = is_string($mailerName) && $mailerName !== '' ? $mailerName : null;

        try {
            $factory = $this->resolveMailFactory();
            $mailer = $resolvedMailerName !== null
                ? $factory->mailer($resolvedMailerName)
                : $factory->mailer();

            $pending = $mailer->to($to);
            if ($cc !== []) {
                $pending->cc($cc);
            }

            if ($bcc !== []) {
                $pending->bcc($bcc);
            }

            $pending->send($mailable);
        } catch (Throwable $exception) {
            return DestinationResult::failure(
                driver: 'mail',
                message: 'mail_delivery_failed',
                meta: [
                    'error_code' => 'mail_transport_failed',
                    'mailer' => $resolvedMailerName,
                    'exception' => $exception::class,
                ],
            );
        }

        return DestinationResult::success(
            driver: 'mail',
            meta: ['recipients' => count($to)],
        );
    }

    public function isTransactional(): bool
    {
        return false;
    }

    private function resolveMailable(
        mixed $mailableClass,
        AbstractForm $form,
        DestinationPayload $payload,
        string $subject,
    ): ?Mailable {
        if ($mailableClass === null || $mailableClass === '') {
            return new FormSubmissionSummaryMail(
                payload: $payload,
                subjectLine: $subject,
                formId: $form->id(),
            );
        }

        if (! is_string($mailableClass) || ! class_exists($mailableClass) || ! is_subclass_of($mailableClass, Mailable::class)) {
            return null;
        }

        $container = IlluminateContainer::getInstance();
        $instance = $container->make($mailableClass, [
            'payload' => $payload,
            'form' => $form,
        ]);

        return $instance instanceof Mailable ? $instance : null;
    }

    private function resolveMailFactory(): MailFactory
    {
        if ($this->mailer !== null) {
            return $this->mailer;
        }

        $container = IlluminateContainer::getInstance();

        return $container->bound('mail.manager')
            ? $container->make('mail.manager')
            : $container->make(MailFactory::class);
    }

    /**
     * @return list<string>|null
     */
    private function normalizeEmails(mixed $value): ?array
    {
        if ($value === null) {
            return [];
        }

        $candidates = is_string($value) ? [$value] : (is_array($value) ? $value : null);
        if ($candidates === null) {
            return null;
        }

        $emails = [];
        foreach ($candidates as $candidate) {
            if (! is_string($candidate) || ! $this->isValidEmail($candidate)) {
                return null;
            }

            $emails[] = trim($candidate);
        }

        return $emails;
    }

    private function isValidEmail(string $email): bool
    {
        if (preg_match('/[\r\n\0]/', $email) === 1) {
            return false;
        }

        $trimmed = trim($email);

        return $trimmed !== '' && filter_var($trimmed, FILTER_VALIDATE_EMAIL) !== false;
    }

    private function stripHeaderBreaks(string $value): string
    {
        return str_replace(["\r", "\n", "\0"], '', $value);
    }

    /**
     * @return list<string>
     */
    private function normalizeStringList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $result = [];
        foreach ($value as $entry) {
            if (is_string($entry) && $entry !== '') {
                $result[] = $entry;
            }
        }

        return $result;
    }

    /**
     * @param  array<string, array{old: mixed, new: mixed}>  $changes
     * @param  list<string>  $redactedPaths
     * @return array<string, array{old: mixed, new: mixed}>
     */
    private function redactChanges(array $changes, array $redactedPaths): array
    {
        $patterns = $this->compilePatterns($redactedPaths);
        if ($patterns === []) {
            return $changes;
        }

        $redacted = [];
        foreach ($changes as $path => $entry) {
            $segments = explode('.', $path);
            $redacted[$path] = [
                'old' => $this->maskNestedValue($entry['old'], $segments, $patterns),
                'new' => $this->maskNestedValue($entry['new'], $segments, $patterns),
            ];
        }

        return $redacted;
    }

    /**
     * @param  array<string, array{old: mixed, new: mixed}>  $changes
     * @param  list<string>  $excludePaths
     * @return array<string, array{old: mixed, new: mixed}>
     */
    private function forgetExcludedChanges(array $changes, array $excludePaths): array
    {
        $patterns = $this->compilePatterns($excludePaths);
        if ($patterns === []) {
            return $changes;
        }

        $filtered = [];
        foreach ($changes as $path => $entry) {
            $segments = explode('.', $path);
            if ($this->matchesAnyPattern($segments, $patterns)) {
                continue;
            }

            $filtered[$path] = [
                'old' => $this->forgetNestedValue($entry['old'], $segments, $patterns),
                'new' => $this->forgetNestedValue($entry['new'], $segments, $patterns),
            ];
        }

        return $filtered;
    }

    /**
     * @param  list<string>  $currentSegments
     * @param  list<list<string>>  $patterns
     */
    private function maskNestedValue(mixed $value, array $currentSegments, array $patterns): mixed
    {
        if ($value === null) {
            return null;
        }

        if ($this->matchesAnyPattern($currentSegments, $patterns)) {
            return Redactor::MASK;
        }

        if (! is_array($value)) {
            return $value;
        }

        $masked = [];
        foreach ($value as $key => $item) {
            $masked[$key] = $this->maskNestedValue($item, [...$currentSegments, (string) $key], $patterns);
        }

        return $masked;
    }

    /**
     * @param  list<string>  $currentSegments
     * @param  list<list<string>>  $patterns
     */
    private function forgetNestedValue(mixed $value, array $currentSegments, array $patterns): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $cleaned = [];
        foreach ($value as $key => $item) {
            $nextSegments = [...$currentSegments, (string) $key];
            if ($this->matchesAnyPattern($nextSegments, $patterns)) {
                continue;
            }

            $cleaned[$key] = $this->forgetNestedValue($item, $nextSegments, $patterns);
        }

        return $cleaned;
    }

    /**
     * @param  list<string>  $paths
     * @return list<list<string>>
     */
    private function compilePatterns(array $paths): array
    {
        $patterns = [];
        foreach ($paths as $path) {
            $trimmed = trim($path);
            if ($trimmed !== '') {
                $patterns[] = explode('.', $trimmed);
            }
        }

        return $patterns;
    }

    /**
     * @param  list<string>  $segments
     * @param  list<list<string>>  $patterns
     */
    private function matchesAnyPattern(array $segments, array $patterns): bool
    {
        $count = count($segments);

        foreach ($patterns as $pattern) {
            if (count($pattern) > $count) {
                continue;
            }

            $matched = true;
            foreach ($pattern as $index => $segment) {
                if ($segment !== '*' && $segment !== $segments[$index]) {
                    $matched = false;

                    break;
                }
            }

            if ($matched) {
                return true;
            }
        }

        return false;
    }
}
