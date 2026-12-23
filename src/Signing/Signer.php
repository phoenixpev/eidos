<?php

declare(strict_types=1);

namespace Eidos\Forms\Signing;

use Closure;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Support\PathResolver;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final class Signer
{
    public const string SOURCE_SUBMITTER = 'submitter';

    public const string SOURCE_FROM_FIELDS = 'from_fields';

    public const string SOURCE_EMAIL = 'email';

    public const string SOURCE_USER = 'user';

    public const string SOURCE_CUSTOM = 'custom';

    private bool $signsAtSubmission = false;

    private bool $isOptional = false;

    private ?string $label = null;

    /**
     * @param  (Closure(FormSubmission): mixed)|null  $resolver
     */
    private function __construct(
        public readonly string $source,
        public readonly ?string $emailField = null,
        public readonly ?string $nameField = null,
        public readonly ?string $staticEmail = null,
        public readonly ?string $staticName = null,
        public readonly ?Closure $resolver = null,
    ) {}

    public static function submitter(): self
    {
        return new self(source: self::SOURCE_SUBMITTER);
    }

    public static function fromFields(string $email, string $name): self
    {
        $cleanEmail = trim($email);
        $cleanName = trim($name);
        if ($cleanEmail === '' || $cleanName === '') {
            throw new InvalidArgumentException('Signer email and name field paths must not be empty.');
        }

        return new self(
            source: self::SOURCE_FROM_FIELDS,
            emailField: $cleanEmail,
            nameField: $cleanName,
        );
    }

    public static function email(string $address, string $name): self
    {
        $cleanEmail = trim($address);
        if ($cleanEmail === '' || preg_match('/[\r\n\0]/', $cleanEmail) === 1 || filter_var($cleanEmail, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException("Invalid signer email address [{$address}].");
        }

        $cleanName = trim($name);

        return new self(
            source: self::SOURCE_EMAIL,
            staticEmail: $cleanEmail,
            staticName: $cleanName !== '' ? $cleanName : $cleanEmail,
        );
    }

    /**
     * @param  Closure(FormSubmission): ?Authenticatable  $resolver
     */
    public static function user(Closure $resolver): self
    {
        return new self(source: self::SOURCE_USER, resolver: $resolver);
    }

    /**
     * @param  Closure(FormSubmission): ?SignerIdentity  $resolver
     */
    public static function custom(Closure $resolver): self
    {
        return new self(source: self::SOURCE_CUSTOM, resolver: $resolver);
    }

    public function atSubmission(bool $inline = true): self
    {
        if ($this->source !== self::SOURCE_SUBMITTER) {
            throw new InvalidArgumentException('Only Signer::submitter() may sign inline at submission.');
        }

        $this->signsAtSubmission = $inline;

        return $this;
    }

    public function optional(bool $optional = true): self
    {
        $this->isOptional = $optional;

        return $this;
    }

    public function label(string $label): self
    {
        $trimmed = trim($label);
        $this->label = $trimmed !== '' ? $trimmed : null;

        return $this;
    }

    public function signsAtSubmission(): bool
    {
        return $this->signsAtSubmission;
    }

    public function isOptional(): bool
    {
        return $this->isOptional;
    }

    public function getLabel(string $fallbackRole): string
    {
        return $this->label ?? ucfirst(str_replace(['_', '-'], ' ', $fallbackRole));
    }

    public function requiresAuthenticatedUser(): bool
    {
        return $this->source === self::SOURCE_USER;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function resolveIdentity(FormSubmission $submission, array $values): ?SignerIdentity
    {
        return match ($this->source) {
            self::SOURCE_EMAIL => new SignerIdentity(
                name: $this->staticName ?? $this->staticEmail ?? '',
                email: $this->staticEmail ?? '',
            ),
            self::SOURCE_FROM_FIELDS => $this->resolveFromFields($values),
            self::SOURCE_SUBMITTER => $this->resolveSubmitter($submission),
            self::SOURCE_USER => $this->resolveUser($submission),
            self::SOURCE_CUSTOM => $this->resolveCustom($submission),
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function resolveFromFields(array $values): ?SignerIdentity
    {
        $emailRaw = $this->emailField !== null ? PathResolver::get($values, $this->emailField) : null;
        $nameRaw = $this->nameField !== null ? PathResolver::get($values, $this->nameField) : null;
        $email = is_string($emailRaw) ? trim($emailRaw) : '';

        if ($email === '' || preg_match('/[\r\n\0]/', $email) === 1 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        $name = is_string($nameRaw) && trim($nameRaw) !== '' ? trim($nameRaw) : $email;

        return new SignerIdentity(name: $name, email: $email);
    }

    private function resolveSubmitter(FormSubmission $submission): ?SignerIdentity
    {
        $submitter = $submission->submitter;
        if ($submitter instanceof Authenticatable) {
            $email = $submitter instanceof Model ? $submitter->getAttribute('email') : null;
            $name = $submitter instanceof Model ? $submitter->getAttribute('name') : null;
            if (is_string($email) && filter_var(trim($email), FILTER_VALIDATE_EMAIL) !== false) {
                $authId = $submitter->getAuthIdentifier();

                return new SignerIdentity(
                    name: is_string($name) && trim($name) !== '' ? trim($name) : trim($email),
                    email: trim($email),
                    userType: $submitter instanceof Model ? $submitter->getMorphClass() : $submitter::class,
                    userId: $authId !== null ? (string) $authId : null,
                );
            }
        }

        $guestEmail = $submission->getAttribute('guest_email');
        if (is_string($guestEmail) && filter_var(trim($guestEmail), FILTER_VALIDATE_EMAIL) !== false) {
            return new SignerIdentity(
                name: trim($guestEmail),
                email: trim($guestEmail),
            );
        }

        return null;
    }

    private function resolveUser(FormSubmission $submission): ?SignerIdentity
    {
        if ($this->resolver === null) {
            return null;
        }

        $user = ($this->resolver)($submission);
        if (! $user instanceof Authenticatable) {
            return null;
        }

        $email = $user instanceof Model ? $user->getAttribute('email') : null;
        $name = $user instanceof Model ? $user->getAttribute('name') : null;
        if (! is_string($email) || filter_var(trim($email), FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        $authId = $user->getAuthIdentifier();

        return new SignerIdentity(
            name: is_string($name) && trim($name) !== '' ? trim($name) : trim($email),
            email: trim($email),
            userType: $user instanceof Model ? $user->getMorphClass() : $user::class,
            userId: $authId !== null ? (string) $authId : null,
        );
    }

    private function resolveCustom(FormSubmission $submission): ?SignerIdentity
    {
        if ($this->resolver === null) {
            return null;
        }

        $identity = ($this->resolver)($submission);
        if (! $identity instanceof SignerIdentity) {
            return null;
        }

        $email = trim($identity->email);
        if ($email === '' || preg_match('/[\r\n\0]/', $email) === 1 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        return $identity;
    }
}
