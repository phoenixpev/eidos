<?php

declare(strict_types=1);

namespace Eidos\Forms\Reminders;

use Carbon\CarbonInterval;
use Closure;
use Eidos\Forms\Drivers\Draft\DraftRecord;
use InvalidArgumentException;

final class DraftReminders
{
    /** @var list<CarbonInterval> */
    private array $cadence = [];

    private int $max = 3;

    private ?QuietHours $quietHours = null;

    private bool $quietHoursExplicitlyDisabled = false;

    private bool $includeAuthenticated = true;

    private bool $requireGuestConsent = true;

    /** @var (Closure(DraftRecord): bool)|null */
    private ?Closure $stopWhen = null;

    private ?string $subject = null;

    private ?string $view = null;

    public static function make(): self
    {
        return new self;
    }

    public function after(CarbonInterval|string|int $interval): self
    {
        $this->cadence = [self::parseInterval($interval)];

        return $this;
    }

    public function then(CarbonInterval|string|int $interval): self
    {
        $this->cadence[] = self::parseInterval($interval);

        return $this;
    }

    public function max(int $max): self
    {
        if ($max < 1 || $max > 255) {
            throw new InvalidArgumentException('Reminder max must be between 1 and 255.');
        }

        $this->max = $max;

        return $this;
    }

    public function quietHours(string $from, string $to): self
    {
        $this->quietHours = QuietHours::make($from, $to);
        $this->quietHoursExplicitlyDisabled = false;

        return $this;
    }

    public function withoutQuietHours(): self
    {
        $this->quietHours = null;
        $this->quietHoursExplicitlyDisabled = true;

        return $this;
    }

    public function includeAuthenticated(bool $include = true): self
    {
        $this->includeAuthenticated = $include;

        return $this;
    }

    public function requireGuestConsent(bool $require = true): self
    {
        $this->requireGuestConsent = $require;

        return $this;
    }

    /**
     * @param  Closure(DraftRecord): bool  $predicate
     */
    public function stopWhen(Closure $predicate): self
    {
        $this->stopWhen = $predicate;

        return $this;
    }

    public function subject(string $subject): self
    {
        $trimmed = trim(str_replace(["\r", "\n", "\0"], '', $subject));
        $this->subject = $trimmed !== '' ? $trimmed : null;

        return $this;
    }

    public function view(string $view): self
    {
        $trimmed = trim($view);
        $this->view = $trimmed !== '' ? $trimmed : null;

        return $this;
    }

    /**
     * @throws RemindersRequireDatabaseDraftsException
     */
    public static function assertSupportedDraftDriver(string $driver): void
    {
        $normalized = strtolower(trim($driver));
        if ($normalized !== 'database') {
            throw RemindersRequireDatabaseDraftsException::forDriver($normalized === '' ? 'unknown' : $normalized);
        }
    }

    /**
     * @return list<CarbonInterval>
     */
    public function getCadence(): array
    {
        if ($this->cadence === []) {
            return [CarbonInterval::days(1)];
        }

        return $this->cadence;
    }

    public function offsetForSequence(int $sequence): CarbonInterval
    {
        $cadence = $this->getCadence();
        $index = max(0, min($sequence, count($cadence) - 1));

        return $cadence[$index];
    }

    public function getMax(): int
    {
        return $this->max;
    }

    public function getQuietHours(?QuietHours $default = null): ?QuietHours
    {
        if ($this->quietHoursExplicitlyDisabled) {
            return null;
        }

        return $this->quietHours ?? $default;
    }

    public function includesAuthenticated(): bool
    {
        return $this->includeAuthenticated;
    }

    public function requiresGuestConsent(): bool
    {
        return $this->requireGuestConsent;
    }

    /**
     * @return (Closure(DraftRecord): bool)|null
     */
    public function getStopWhen(): ?Closure
    {
        return $this->stopWhen;
    }

    public function getSubject(): ?string
    {
        return $this->subject;
    }

    public function getView(): ?string
    {
        return $this->view;
    }

    public static function parseInterval(CarbonInterval|string|int $interval): CarbonInterval
    {
        if ($interval instanceof CarbonInterval) {
            return $interval;
        }

        if (is_int($interval)) {
            if ($interval < 1) {
                throw new InvalidArgumentException('Reminder interval in seconds must be positive.');
            }

            return CarbonInterval::seconds($interval);
        }

        $trimmed = strtolower(trim($interval));
        if ($trimmed === '') {
            throw new InvalidArgumentException('Reminder interval must not be empty.');
        }

        if (preg_match('/\A(\d+)\s*(minute|minutes|min|mins|hour|hours|hr|hrs|day|days|week|weeks)\z/', $trimmed, $matches) === 1) {
            $amount = (int) $matches[1];
            if ($amount < 1) {
                throw new InvalidArgumentException("Reminder interval [{$interval}] must be positive.");
            }

            return match ($matches[2]) {
                'minute', 'minutes', 'min', 'mins' => CarbonInterval::minutes($amount),
                'hour', 'hours', 'hr', 'hrs' => CarbonInterval::hours($amount),
                'week', 'weeks' => CarbonInterval::weeks($amount),
                default => CarbonInterval::days($amount),
            };
        }

        $parsed = CarbonInterval::fromString($trimmed);
        if (! $parsed instanceof CarbonInterval || $parsed->totalSeconds <= 0) {
            throw new InvalidArgumentException("Invalid reminder interval [{$interval}].");
        }

        return $parsed;
    }
}
