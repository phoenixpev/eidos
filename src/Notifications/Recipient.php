<?php

declare(strict_types=1);

namespace Eidos\Forms\Notifications;

use Closure;
use Eidos\Forms\Contracts\NotificationRecipientResolverContract;
use Eidos\Forms\Models\FormSubmission;
use Illuminate\Contracts\Auth\Authenticatable;
use InvalidArgumentException;

final readonly class Recipient
{
    public const TYPE_EMAIL = 'email';

    public const TYPE_USERS = 'users';

    public const TYPE_USER = 'user';

    public const TYPE_ABILITY = 'ability';

    public const TYPE_SUBMITTER = 'submitter';

    public const TYPE_FROM_FIELD = 'from_field';

    public const TYPE_STAGE_CANDIDATES = 'stage_candidates';

    public const TYPE_SLACK_WEBHOOK = 'slack_webhook';

    public const TYPE_SLACK = 'slack';

    public const TYPE_TEAMS = 'teams';

    public const TYPE_CUSTOM = 'custom';

    /**
     * @param  array<int, Authenticatable>|null  $staticUsers
     * @param  (Closure(FormSubmission, NotificationTriggerContext): mixed)|null  $callback
     */
    private function __construct(
        public string $type,
        public ?string $address = null,
        public ?string $name = null,
        public ?string $fieldPath = null,
        public ?string $namePath = null,
        public ?string $routeKey = null,
        public ?string $ability = null,
        public ?array $staticUsers = null,
        public ?Closure $callback = null,
        public ?NotificationRecipientResolverContract $resolver = null,
    ) {}

    public static function email(string $address, ?string $name = null): self
    {
        $trimmed = trim($address);
        if ($trimmed === '' || preg_match('/[\r\n\0]/', $trimmed) === 1 || filter_var($trimmed, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException("Invalid recipient email address [{$address}].");
        }

        return new self(
            type: self::TYPE_EMAIL,
            address: $trimmed,
            name: $name !== null && trim($name) !== '' ? trim($name) : null,
        );
    }

    /**
     * @param  array<int, Authenticatable>|Closure(FormSubmission, NotificationTriggerContext): iterable<Authenticatable>  $users
     */
    public static function users(array|Closure $users): self
    {
        if ($users instanceof Closure) {
            return new self(type: self::TYPE_USERS, callback: $users);
        }

        return new self(type: self::TYPE_USERS, staticUsers: array_values($users));
    }

    /**
     * @param  Closure(FormSubmission, NotificationTriggerContext): ?Authenticatable  $resolver
     */
    public static function user(Closure $resolver): self
    {
        return new self(type: self::TYPE_USER, callback: $resolver);
    }

    /**
     * @param  Closure(FormSubmission, NotificationTriggerContext): iterable<Authenticatable>  $candidates
     */
    public static function ability(string $ability, Closure $candidates): self
    {
        $trimmed = trim($ability);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Recipient ability name must not be empty.');
        }

        return new self(type: self::TYPE_ABILITY, ability: $trimmed, callback: $candidates);
    }

    public static function submitter(): self
    {
        return new self(type: self::TYPE_SUBMITTER);
    }

    public static function fromField(string $path, ?string $namePath = null): self
    {
        $trimmed = trim($path);
        if ($trimmed === '' || preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1) {
            throw new InvalidArgumentException('Recipient field path must be a non-empty string without control characters.');
        }

        $normalizedNamePath = $namePath !== null && trim($namePath) !== '' ? trim($namePath) : null;

        return new self(
            type: self::TYPE_FROM_FIELD,
            fieldPath: $trimmed,
            namePath: $normalizedNamePath,
        );
    }

    public static function stageCandidates(): self
    {
        return new self(type: self::TYPE_STAGE_CANDIDATES);
    }

    public static function slackWebhook(string $routeKey): self
    {
        $trimmed = trim($routeKey);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Slack webhook route key must not be empty.');
        }

        return new self(type: self::TYPE_SLACK_WEBHOOK, routeKey: $trimmed);
    }

    public static function slack(string $channel): self
    {
        $trimmed = trim($channel);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Slack channel must not be empty.');
        }

        return new self(type: self::TYPE_SLACK, address: $trimmed);
    }

    public static function teams(string $routeKey): self
    {
        $trimmed = trim($routeKey);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Teams webhook route key must not be empty.');
        }

        return new self(type: self::TYPE_TEAMS, routeKey: $trimmed);
    }

    public static function custom(NotificationRecipientResolverContract $resolver): self
    {
        return new self(type: self::TYPE_CUSTOM, resolver: $resolver);
    }

    public function isAnswerSupplied(): bool
    {
        return $this->type === self::TYPE_FROM_FIELD;
    }

    public function forcedChannel(): ?string
    {
        return match ($this->type) {
            self::TYPE_EMAIL, self::TYPE_FROM_FIELD => 'mail',
            self::TYPE_SLACK_WEBHOOK => 'slack_webhook',
            self::TYPE_SLACK => 'slack',
            self::TYPE_TEAMS => 'teams',
            default => null,
        };
    }
}
