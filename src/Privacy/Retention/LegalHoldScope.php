<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy\Retention;

use Eidos\Forms\Privacy\Dsr\SubjectIdentity;
use InvalidArgumentException;

final readonly class LegalHoldScope
{
    public const TYPE_SUBMISSION = 'submission';

    public const TYPE_SUBJECT = 'subject';

    public const TYPE_FORM = 'form';

    public const TYPE_TENANT = 'tenant';

    private function __construct(
        public string $type,
        public ?string $ref = null,
        public ?SubjectIdentity $subject = null,
    ) {}

    public static function submission(string $submissionId): self
    {
        $trimmed = trim($submissionId);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Submission legal hold requires a non-empty submission ID.');
        }

        return new self(self::TYPE_SUBMISSION, $trimmed);
    }

    public static function subject(SubjectIdentity $subject): self
    {
        if ($subject->isEmpty()) {
            throw new InvalidArgumentException('Subject legal hold requires at least one identifier.');
        }

        return new self(self::TYPE_SUBJECT, null, $subject);
    }

    public static function form(string $formKey): self
    {
        $trimmed = trim($formKey);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Form legal hold requires a non-empty form key.');
        }

        return new self(self::TYPE_FORM, $trimmed);
    }

    public static function tenant(string|int $tenantId): self
    {
        $trimmed = trim((string) $tenantId);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Tenant legal hold requires a non-empty tenant ID.');
        }

        return new self(self::TYPE_TENANT, $trimmed);
    }
}
