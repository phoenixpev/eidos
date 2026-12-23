<?php

declare(strict_types=1);

namespace Eidos\Forms\Notifications;

final readonly class NotificationTrigger
{
    public const TYPE_PROCESSED = 'processed';

    public const TYPE_EDITED = 'edited';

    public const TYPE_TRANSITION = 'transition';

    public const TYPE_STAGE_ENTERED = 'stage_entered';

    public const TYPE_SLA_BREACHED = 'sla_breached';

    public const TYPE_ENVELOPE_COMPLETED = 'envelope_completed';

    public const TYPE_ENVELOPE_DECLINED = 'envelope_declined';

    public const TYPE_DOCUMENT_GENERATED = 'document_generated';

    private function __construct(
        public string $type,
        public ?string $parameter = null,
    ) {}

    public static function processed(): self
    {
        return new self(self::TYPE_PROCESSED);
    }

    public static function edited(): self
    {
        return new self(self::TYPE_EDITED);
    }

    public static function transition(string $name): self
    {
        return new self(self::TYPE_TRANSITION, trim($name));
    }

    public static function stageEntered(string $stage): self
    {
        return new self(self::TYPE_STAGE_ENTERED, trim($stage));
    }

    public static function slaBreached(): self
    {
        return new self(self::TYPE_SLA_BREACHED);
    }

    public static function envelopeCompleted(?string $envelope = null): self
    {
        $normalized = $envelope !== null ? trim($envelope) : null;

        return new self(self::TYPE_ENVELOPE_COMPLETED, $normalized !== '' ? $normalized : null);
    }

    public static function envelopeDeclined(?string $envelope = null): self
    {
        $normalized = $envelope !== null ? trim($envelope) : null;

        return new self(self::TYPE_ENVELOPE_DECLINED, $normalized !== '' ? $normalized : null);
    }

    public static function documentGenerated(string $templateKey): self
    {
        return new self(self::TYPE_DOCUMENT_GENERATED, trim($templateKey));
    }

    public static function fromKey(string $key): self
    {
        $trimmed = trim($key);
        if (! str_contains($trimmed, ':')) {
            return new self($trimmed);
        }

        [$type, $parameter] = explode(':', $trimmed, 2);

        return new self(trim($type), trim($parameter) !== '' ? trim($parameter) : null);
    }

    public function toKey(): string
    {
        if ($this->parameter === null || $this->parameter === '') {
            return $this->type;
        }

        return $this->type.':'.$this->parameter;
    }

    public function matches(self|string $other): bool
    {
        $candidate = $other instanceof self ? $other : self::fromKey($other);

        if ($this->type !== $candidate->type) {
            return false;
        }

        if ($this->parameter === null || $this->parameter === '') {
            return true;
        }

        return $this->parameter === $candidate->parameter;
    }
}
