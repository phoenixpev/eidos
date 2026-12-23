<?php

declare(strict_types=1);

namespace Eidos\Forms\Notifications;

use Closure;
use Eidos\Forms\Models\FormSubmission;
use Illuminate\Mail\Attachment as MailAttachment;
use InvalidArgumentException;

final readonly class Attachment
{
    public const TYPE_UPLOADS = 'uploads';

    public const TYPE_SUBMISSION_PDF = 'submission_pdf';

    public const TYPE_DOCUMENT = 'document';

    public const TYPE_CERTIFICATE = 'certificate';

    public const TYPE_FILE = 'file';

    /**
     * @param  list<string>  $paths
     * @param  (Closure(FormSubmission): ?MailAttachment)|null  $resolver
     */
    private function __construct(
        public string $type,
        public array $paths = [],
        public ?string $filename = null,
        public ?string $templateKey = null,
        public ?string $envelopeKey = null,
        public ?Closure $resolver = null,
    ) {}

    public static function uploads(string ...$paths): self
    {
        $normalized = [];
        foreach ($paths as $path) {
            $trimmed = trim($path);
            if ($trimmed !== '') {
                $normalized[] = $trimmed;
            }
        }

        if ($normalized === []) {
            throw new InvalidArgumentException('At least one upload field path must be provided to Attachment::uploads().');
        }

        return new self(type: self::TYPE_UPLOADS, paths: $normalized);
    }

    public static function submissionPdf(?string $filename = null): self
    {
        $normalized = $filename !== null && trim($filename) !== '' ? trim($filename) : null;

        return new self(type: self::TYPE_SUBMISSION_PDF, filename: $normalized);
    }

    public static function document(string $templateKey): self
    {
        $trimmed = trim($templateKey);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Document template key must not be empty.');
        }

        return new self(type: self::TYPE_DOCUMENT, templateKey: $trimmed);
    }

    public static function certificate(string $envelopeKey): self
    {
        $trimmed = trim($envelopeKey);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Signing envelope key must not be empty.');
        }

        return new self(type: self::TYPE_CERTIFICATE, envelopeKey: $trimmed);
    }

    /**
     * @param  Closure(FormSubmission): ?MailAttachment  $resolver
     */
    public static function file(Closure $resolver): self
    {
        return new self(type: self::TYPE_FILE, resolver: $resolver);
    }

    public function requiresStoredSubmission(): bool
    {
        return in_array($this->type, [
            self::TYPE_SUBMISSION_PDF,
            self::TYPE_DOCUMENT,
            self::TYPE_CERTIFICATE,
        ], true);
    }
}
