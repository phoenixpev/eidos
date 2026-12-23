<?php

declare(strict_types=1);

namespace Eidos\Forms\Signing;

use Carbon\CarbonInterval;
use Closure;
use Eidos\Forms\Notifications\NotificationTrigger;
use Eidos\Forms\Notifications\Recipient;
use Eidos\Forms\Reminders\DraftReminders;
use InvalidArgumentException;

final class SigningEnvelope
{
    private const string KEY_PATTERN = '/\A[A-Za-z0-9_][A-Za-z0-9_-]{0,63}\z/';

    private ?string $label = null;

    private ?string $documentKey = null;

    /** @var array<string, array{signer: Signer, order: int, when: Closure|null}> */
    private array $signers = [];

    /** @var list<NotificationTrigger> */
    private array $startTriggers = [];

    private CarbonInterval $expiresAfter;

    private ?CarbonInterval $reminderEvery = null;

    private int $reminderMax = 3;

    private DeclinePolicy $declinePolicy = DeclinePolicy::Void;

    private bool $requireDeclineReason = false;

    private ?string $verificationChannel = null;

    /** @var list<Recipient> */
    private array $completionRecipients = [];

    private bool $hideOtherSignatures = false;

    private function __construct(
        private readonly string $key,
    ) {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new InvalidArgumentException("Invalid signing envelope key [{$key}].");
        }

        $this->expiresAfter = CarbonInterval::days(14);
    }

    public static function make(string $key): self
    {
        return new self(trim($key));
    }

    public function label(string $label): self
    {
        $trimmed = trim($label);
        $this->label = $trimmed !== '' ? $trimmed : null;

        return $this;
    }

    public function document(?string $templateKey): self
    {
        $trimmed = $templateKey !== null ? trim($templateKey) : null;
        $this->documentKey = $trimmed !== '' ? $trimmed : null;

        return $this;
    }

    /**
     * @param  (Closure(array<string, mixed>): bool)|null  $when
     */
    public function signer(string $role, Signer $signer, int $order = 1, ?Closure $when = null): self
    {
        $cleanRole = trim($role);
        if ($cleanRole === '' || strlen($cleanRole) > 64) {
            throw new InvalidArgumentException("Invalid signer role [{$role}].");
        }

        if ($order < 1 || $order > 255) {
            throw new InvalidArgumentException('Signer order must be between 1 and 255.');
        }

        $this->signers[$cleanRole] = [
            'signer' => $signer,
            'order' => $order,
            'when' => $when,
        ];

        return $this;
    }

    public function startOn(NotificationTrigger ...$triggers): self
    {
        $this->startTriggers = array_values($triggers);

        return $this;
    }

    public function expiresAfter(CarbonInterval|string|int $interval): self
    {
        $this->expiresAfter = DraftReminders::parseInterval($interval);

        return $this;
    }

    public function reminders(CarbonInterval|string|int $every, int $max = 3): self
    {
        if ($max < 0 || $max > 255) {
            throw new InvalidArgumentException('Signing reminder max must be between 0 and 255.');
        }

        $this->reminderEvery = DraftReminders::parseInterval($every);
        $this->reminderMax = $max;

        return $this;
    }

    public function onDecline(DeclinePolicy $policy): self
    {
        $this->declinePolicy = $policy;

        return $this;
    }

    public function requireDeclineReason(bool $required = true): self
    {
        $this->requireDeclineReason = $required;

        return $this;
    }

    public function verifySignersWith(string|object|null $channel): self
    {
        if ($channel === null) {
            $this->verificationChannel = null;
        } elseif ($channel instanceof \BackedEnum) {
            $this->verificationChannel = (string) $channel->value;
        } elseif (is_string($channel)) {
            $trimmed = trim($channel);
            $this->verificationChannel = $trimmed !== '' ? $trimmed : null;
        } else {
            throw new InvalidArgumentException('Verification channel must be a string, backed enum, or null.');
        }

        return $this;
    }

    public function notifyOnCompletion(Recipient ...$recipients): self
    {
        $this->completionRecipients = array_values($recipients);

        return $this;
    }

    public function hideOtherSignatures(bool $hide = true): self
    {
        $this->hideOtherSignatures = $hide;

        return $this;
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function getLabel(): string
    {
        return $this->label ?? ucfirst(str_replace(['_', '-'], ' ', $this->key));
    }

    public function getDocumentKey(): ?string
    {
        return $this->documentKey;
    }

    /**
     * @return array<string, array{signer: Signer, order: int, when: Closure|null}>
     */
    public function getSigners(): array
    {
        return $this->signers;
    }

    /**
     * @return array<string, string>
     */
    public function getRoleLabels(): array
    {
        $labels = [];
        foreach ($this->signers as $role => $entry) {
            $labels[$role] = $entry['signer']->getLabel($role);
        }

        return $labels;
    }

    /**
     * @return list<NotificationTrigger>
     */
    public function getStartTriggers(): array
    {
        if ($this->startTriggers === []) {
            return [NotificationTrigger::processed()];
        }

        return $this->startTriggers;
    }

    public function matchesTrigger(NotificationTrigger|string $trigger): bool
    {
        foreach ($this->getStartTriggers() as $configured) {
            if ($configured->matches($trigger)) {
                return true;
            }
        }

        return false;
    }

    public function getExpiresAfter(): CarbonInterval
    {
        return $this->expiresAfter;
    }

    public function getReminderEvery(): ?CarbonInterval
    {
        return $this->reminderEvery;
    }

    public function getReminderMax(): int
    {
        return $this->reminderMax;
    }

    public function getDeclinePolicy(): DeclinePolicy
    {
        return $this->declinePolicy;
    }

    public function isDeclineReasonRequired(): bool
    {
        return $this->requireDeclineReason;
    }

    public function getVerificationChannel(): ?string
    {
        return $this->verificationChannel;
    }

    /**
     * @return list<Recipient>
     */
    public function getCompletionRecipients(): array
    {
        return $this->completionRecipients;
    }

    public function shouldHideOtherSignatures(): bool
    {
        return $this->hideOtherSignatures;
    }
}
