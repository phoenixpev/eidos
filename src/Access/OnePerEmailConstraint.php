<?php

declare(strict_types=1);

namespace Eidos\Forms\Access;

use Carbon\CarbonImmutable;
use Eidos\Forms\Access\Models\FormSubmissionClaim;
use Eidos\Forms\Contracts\FormAccessGateContract;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Support\KeyDerivation;
use Eidos\Forms\Support\ScopeHash;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use InvalidArgumentException;

final class OnePerEmailConstraint implements FormAccessGateContract
{
    private bool $requireVerification = true;

    private bool $canonicalizeGmail = false;

    private string $message = 'You have already responded to this form.';

    public function __construct(
        private readonly string $field = 'email',
        private readonly string $claimType = 'email',
    ) {
        if (trim($field) === '') {
            throw new InvalidArgumentException('Submission claim field path must not be empty.');
        }

        if (trim($claimType) === '') {
            throw new InvalidArgumentException('Submission claim type must not be empty.');
        }
    }

    public function key(): string
    {
        return 'one_per_'.$this->claimType;
    }

    public function getField(): string
    {
        return $this->field;
    }

    public function getClaimType(): string
    {
        return $this->claimType;
    }

    public function requiresVerification(): bool
    {
        return $this->requireVerification;
    }

    public function shouldCanonicalizeGmail(): bool
    {
        return $this->canonicalizeGmail;
    }

    public function getMessage(): string
    {
        return $this->message;
    }

    public function requireVerification(bool $required = true): self
    {
        $this->requireVerification = $required;

        return $this;
    }

    public function allowUnverified(): self
    {
        $this->requireVerification = false;

        return $this;
    }

    public function canonicalizeGmail(bool $canonicalize = true): self
    {
        $this->canonicalizeGmail = $canonicalize;

        return $this;
    }

    public function message(string $message): self
    {
        $this->message = $message;

        return $this;
    }

    /**
     * One-per-email/phone constraints are submit constraints; they never lock render.
     */
    public function resolve(FormAccessContext $context): FormAccessState
    {
        return FormAccessState::granted($this->key());
    }

    /**
     * @return array<string, mixed>
     */
    public function lockedDescriptor(FormAccessContext $context): array
    {
        return [];
    }

    public function normalize(string $value): string
    {
        if ($this->claimType === 'phone') {
            return self::normalizePhone($value);
        }

        return self::normalizeEmail($value, $this->canonicalizeGmail);
    }

    public function claimHash(string $value): string
    {
        $normalized = $this->normalize($value);
        $key = KeyDerivation::deriveKey(KeyDerivation::INFO_BLIND_INDEX);

        return hash_hmac('sha256', $this->claimType.':'.$normalized, $key);
    }

    public function scopeHash(string $formKey, int|string|null $tenantId, string $value): string
    {
        return ScopeHash::make(
            TenantContext::normalize($tenantId),
            $formKey,
            $this->claimType,
            $this->claimHash($value),
        );
    }

    public function existsForValue(string $formKey, int|string|null $tenantId, string $value): bool
    {
        return FormSubmissionClaim::query()
            ->where('scope_hash', $this->scopeHash($formKey, $tenantId, $value))
            ->exists();
    }

    /**
     * Atomically record a unique submission claim by `scope_hash`.
     *
     * Must only be called after field verification when `requiresVerification()` is true.
     *
     * @throws FormBuilderException
     */
    public function claim(
        string $formKey,
        int|string|null $tenantId,
        string $value,
        ?string $submissionId = null,
    ): FormSubmissionClaim {
        $normalizedTenant = TenantContext::normalize($tenantId);
        $claimHash = $this->claimHash($value);
        $scopeHash = ScopeHash::make($normalizedTenant, $formKey, $this->claimType, $claimHash);

        try {
            return FormSubmissionClaim::query()->create([
                'scope_hash' => $scopeHash,
                'tenant_id' => $normalizedTenant,
                'form_key' => $formKey,
                'claim_type' => $this->claimType,
                'claim_hash' => $claimHash,
                'submission_id' => $submissionId,
                'claimed_at' => CarbonImmutable::now('UTC'),
            ]);
        } catch (UniqueConstraintViolationException) {
            throw new FormBuilderException(
                message: $this->message,
                errorCode: FormErrorCode::ValidationFailed->value,
                statusCode: 422,
                details: [
                    'reason' => 'already_submitted',
                    'field' => $this->field,
                ],
            );
        }
    }

    public static function releaseForSubmission(string $submissionId): int
    {
        return FormSubmissionClaim::query()
            ->where('submission_id', $submissionId)
            ->delete();
    }

    public static function normalizeEmail(string $email, bool $canonicalizeGmail = false): string
    {
        $normalized = mb_strtolower(trim($email));
        if (! $canonicalizeGmail || ! str_contains($normalized, '@')) {
            return $normalized;
        }

        [$local, $domain] = explode('@', $normalized, 2);
        if (! in_array($domain, ['gmail.com', 'googlemail.com'], true)) {
            return $normalized;
        }

        $plusPos = strpos($local, '+');
        if ($plusPos !== false) {
            $local = substr($local, 0, $plusPos);
        }

        $local = str_replace('.', '', $local);

        return $local.'@gmail.com';
    }

    public static function normalizePhone(string $phone): string
    {
        $trimmed = trim($phone);
        $digits = preg_replace('/\D+/', '', $trimmed);
        $cleanDigits = is_string($digits) ? $digits : '';

        if ($cleanDigits === '') {
            return '';
        }

        return '+'.$cleanDigits;
    }
}
