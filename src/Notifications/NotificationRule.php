<?php

declare(strict_types=1);

namespace Eidos\Forms\Notifications;

use Carbon\CarbonInterval;
use Closure;
use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Enums\Operator;
use Eidos\Forms\Exceptions\NotificationConfigurationException;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Notifications\Models\FormNotificationLog;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Email;
use InvalidArgumentException;

final class NotificationRule
{
    private const KEY_PATTERN = '/\A[A-Za-z0-9_][A-Za-z0-9_.:-]{0,63}\z/';

    private ?string $label = null;

    /** @var list<Condition> */
    private array $conditions = [];

    /** @var list<Closure(FormSubmission): bool> */
    private array $submissionPredicates = [];

    /** @var list<NotificationTrigger> */
    private array $triggers = [];

    /** @var list<Recipient> */
    private array $recipients = [];

    /** @var list<Recipient> */
    private array $cc = [];

    /** @var list<Recipient> */
    private array $bcc = [];

    private ?Recipient $replyTo = null;

    /** @var list<string>|null */
    private ?array $channels = null;

    private ?string $subject = null;

    private ?string $intro = null;

    /** @var list<string> */
    private array $lines = [];

    private ?string $markdownView = null;

    private ?string $bladeView = null;

    private ?Closure $slackBlocksBuilder = null;

    private ?Closure $teamsCardBuilder = null;

    private bool $includeSummary = false;

    /** @var list<string>|null */
    private ?array $summaryOnly = null;

    /** @var list<string> */
    private array $summaryExcept = [];

    private bool $includeViewLink = false;

    private bool $includeEditLink = false;

    /** @var list<string> */
    private array $revealFields = [];

    /** @var list<Attachment> */
    private array $attachments = [];

    private string $category = FormNotificationLog::CATEGORY_TRANSACTIONAL;

    private int|CarbonInterval|null $delay = null;

    private ?string $queue = null;

    private Closure|string|null $locale = null;

    private bool $allowAnswerRecipients = false;

    private int $maxAnswerRecipientsPerSubmission = 1;

    private bool $onlyOncePerSubmission = false;

    private bool $requireVerifiedEmail = false;

    private function __construct(
        private readonly string $key,
    ) {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new InvalidArgumentException("Invalid notification rule key [{$key}].");
        }
    }

    public static function make(string $key): self
    {
        return new self(trim($key));
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function label(string $label): self
    {
        $this->label = trim($label);

        return $this;
    }

    public function getLabel(): string
    {
        return $this->label !== null && $this->label !== ''
            ? $this->label
            : Str::headline(ltrim($this->key, '_'));
    }

    /**
     * @param  Condition|array<string, mixed>|string  $fieldOrCondition
     */
    public function when(
        Condition|array|string $fieldOrCondition,
        Operator|string|null $operator = null,
        mixed $value = null,
    ): self {
        if ($fieldOrCondition instanceof Condition) {
            $this->conditions[] = $fieldOrCondition;

            return $this;
        }

        if (is_array($fieldOrCondition)) {
            $this->conditions[] = Condition::fromArray($fieldOrCondition);

            return $this;
        }

        if ($operator === null) {
            throw new InvalidArgumentException('An operator is required when calling NotificationRule::when() with a field path.');
        }

        $this->conditions[] = Condition::where($fieldOrCondition, $operator, $value);

        return $this;
    }

    /**
     * @param  array<string, mixed>  $ast
     */
    public function whenAst(array $ast): self
    {
        $this->conditions[] = Condition::fromArray($ast);

        return $this;
    }

    /**
     * @param  Closure(FormSubmission): bool  $predicate
     */
    public function whenSubmission(Closure $predicate): self
    {
        $this->submissionPredicates[] = $predicate;

        return $this;
    }

    public function on(NotificationTrigger ...$triggers): self
    {
        $this->triggers = array_values($triggers);

        return $this;
    }

    public function to(Recipient ...$recipients): self
    {
        foreach ($recipients as $recipient) {
            $this->recipients[] = $recipient;
        }

        return $this;
    }

    public function cc(Recipient ...$recipients): self
    {
        foreach ($recipients as $recipient) {
            $this->cc[] = $recipient;
        }

        return $this;
    }

    public function bcc(Recipient ...$recipients): self
    {
        foreach ($recipients as $recipient) {
            $this->bcc[] = $recipient;
        }

        return $this;
    }

    public function replyTo(Recipient $recipient): self
    {
        $this->replyTo = $recipient;

        return $this;
    }

    /**
     * @param  list<string>  $channels
     */
    public function via(array $channels): self
    {
        $normalized = [];
        foreach ($channels as $channel) {
            $trimmed = trim($channel);
            if ($trimmed !== '' && ! in_array($trimmed, $normalized, true)) {
                $normalized[] = $trimmed;
            }
        }

        $this->channels = $normalized;

        return $this;
    }

    public function subject(string $subject): self
    {
        $this->subject = $subject;

        return $this;
    }

    public function intro(string $intro): self
    {
        $this->intro = $intro;

        return $this;
    }

    public function line(string $line): self
    {
        $this->lines[] = $line;

        return $this;
    }

    /**
     * @param  list<string>  $lines
     */
    public function lines(array $lines): self
    {
        foreach ($lines as $line) {
            $this->lines[] = $line;
        }

        return $this;
    }

    public function markdown(string $view): self
    {
        $this->markdownView = trim($view);

        return $this;
    }

    public function view(string $view): self
    {
        $this->bladeView = trim($view);

        return $this;
    }

    /**
     * @param  Closure(FormSubmission, array<string, mixed>, NotificationTriggerContext): list<array<string, mixed>>  $builder
     */
    public function slackBlocks(Closure $builder): self
    {
        $this->slackBlocksBuilder = $builder;

        return $this;
    }

    /**
     * @param  Closure(FormSubmission, array<string, mixed>, NotificationTriggerContext): array<string, mixed>  $builder
     */
    public function teamsCard(Closure $builder): self
    {
        $this->teamsCardBuilder = $builder;

        return $this;
    }

    /**
     * @param  list<string>|null  $only
     * @param  list<string>  $except
     */
    public function includeSummary(?array $only = null, array $except = []): self
    {
        $this->includeSummary = true;
        $this->summaryOnly = $only;
        $this->summaryExcept = $except;

        return $this;
    }

    public function includeViewLink(bool $include = true): self
    {
        $this->includeViewLink = $include;

        return $this;
    }

    public function includeEditLink(bool $include = true): self
    {
        $this->includeEditLink = $include;

        return $this;
    }

    /**
     * @param  list<string>  $paths
     */
    public function revealFields(array $paths): self
    {
        $this->revealFields = array_values(array_unique(array_merge($this->revealFields, $paths)));

        return $this;
    }

    public function attach(Attachment ...$attachments): self
    {
        foreach ($attachments as $attachment) {
            $this->attachments[] = $attachment;
        }

        return $this;
    }

    public function category(string $category): self
    {
        $normalized = strtolower(trim($category));
        if (! in_array($normalized, [FormNotificationLog::CATEGORY_TRANSACTIONAL, FormNotificationLog::CATEGORY_REMINDER], true)) {
            throw new NotificationConfigurationException("Invalid notification category [{$category}]. Expected 'transactional' or 'reminder'.");
        }

        $this->category = $normalized;

        return $this;
    }

    public function delay(string|CarbonInterval|int $delay): self
    {
        if (is_int($delay)) {
            $this->delay = max(0, $delay);

            return $this;
        }

        if ($delay instanceof CarbonInterval) {
            $this->delay = $delay;

            return $this;
        }

        try {
            $interval = CarbonInterval::fromString(trim($delay));
        } catch (\Throwable $exception) {
            throw new InvalidArgumentException("Invalid notification delay [{$delay}].", previous: $exception);
        }

        $this->delay = $interval;

        return $this;
    }

    public function queue(?string $queue): self
    {
        $trimmed = $queue !== null ? trim($queue) : null;
        $this->queue = $trimmed !== '' ? $trimmed : null;

        return $this;
    }

    public function locale(Closure|string|null $locale): self
    {
        $this->locale = is_string($locale) ? (trim($locale) !== '' ? trim($locale) : null) : $locale;

        return $this;
    }

    public function allowAnswerRecipients(int $maxPerSubmission = 1): self
    {
        if ($maxPerSubmission < 1) {
            throw new InvalidArgumentException('allowAnswerRecipients maxPerSubmission must be at least 1.');
        }

        $this->allowAnswerRecipients = true;
        $this->maxAnswerRecipientsPerSubmission = $maxPerSubmission;

        return $this;
    }

    public function onlyOncePerSubmission(bool $onlyOnce = true): self
    {
        $this->onlyOncePerSubmission = $onlyOnce;

        return $this;
    }

    public function requireVerifiedEmail(bool $require = true): self
    {
        $this->requireVerifiedEmail = $require;

        return $this;
    }

    /**
     * Validate compile-time notification safety invariants for this rule against its form.
     *
     * @throws NotificationConfigurationException
     */
    public function compileCheck(AbstractForm $form): void
    {
        $storesSubmissions = $form->getConfig()->getSubmissionConfig()?->enabled === true;

        $fieldMap = null;
        foreach ($this->attachments as $attachment) {
            if ($attachment->requiresStoredSubmission() && ! $storesSubmissions) {
                throw new NotificationConfigurationException(
                    "Notification rule [{$this->key}] uses Attachment::{$attachment->type} which requires storeSubmissions() to be enabled.",
                    context: ['rule_key' => $this->key, 'form_key' => $form->id()],
                );
            }

            if ($attachment->type === Attachment::TYPE_UPLOADS) {
                $fieldMap ??= $this->collectFields($form->resolvedSchema());
                foreach ($attachment->paths as $path) {
                    $field = $fieldMap[$path] ?? null;
                    if (! $field instanceof FileUpload) {
                        throw new NotificationConfigurationException(
                            "Notification rule [{$this->key}] Attachment::uploads('{$path}') must target a FileUpload field.",
                            context: ['rule_key' => $this->key, 'form_key' => $form->id(), 'field' => $path],
                        );
                    }
                }
            }
        }

        if ($this->channels !== null && in_array('slack', $this->channels, true) && ! class_exists('Illuminate\\Notifications\\Slack\\SlackMessage')) {
            throw new NotificationConfigurationException(
                "Notification rule [{$this->key}] uses the 'slack' channel, which requires laravel/slack-notification-channel to be installed.",
                context: ['rule_key' => $this->key, 'form_key' => $form->id()],
            );
        }

        foreach (['cc' => $this->cc, 'bcc' => $this->bcc] as $header => $headerRecipients) {
            foreach ($headerRecipients as $headerRecipient) {
                if ($headerRecipient->type === Recipient::TYPE_FROM_FIELD) {
                    throw new NotificationConfigurationException(
                        "Notification rule [{$this->key}] cannot use Recipient::fromField('{$headerRecipient->fieldPath}') in {$header}().",
                        context: [
                            'rule_key' => $this->key,
                            'form_key' => $form->id(),
                            'field' => $headerRecipient->fieldPath,
                            'header' => $header,
                        ],
                    );
                }
            }
        }

        $allRecipients = [...$this->recipients, ...$this->cc, ...$this->bcc];
        if ($this->replyTo !== null) {
            $allRecipients[] = $this->replyTo;
        }

        foreach ($allRecipients as $recipient) {
            if ($recipient->type === Recipient::TYPE_SLACK && ! class_exists('Illuminate\\Notifications\\Slack\\SlackMessage')) {
                throw new NotificationConfigurationException(
                    "Notification rule [{$this->key}] uses Recipient::slack(), which requires laravel/slack-notification-channel to be installed.",
                    context: ['rule_key' => $this->key, 'form_key' => $form->id()],
                );
            }

            if ($recipient->type !== Recipient::TYPE_FROM_FIELD) {
                continue;
            }

            if (! $this->allowAnswerRecipients) {
                throw new NotificationConfigurationException(
                    "Notification rule [{$this->key}] uses Recipient::fromField('{$recipient->fieldPath}') without calling allowAnswerRecipients().",
                    context: ['rule_key' => $this->key, 'form_key' => $form->id(), 'field' => $recipient->fieldPath],
                );
            }

            $fieldMap ??= $this->collectFields($form->resolvedSchema());
            $path = $recipient->fieldPath ?? '';
            $field = $fieldMap[$path] ?? null;
            if (! $field instanceof FieldContract) {
                throw new NotificationConfigurationException(
                    "Notification rule [{$this->key}] references unknown answer recipient field [{$path}].",
                    context: ['rule_key' => $this->key, 'form_key' => $form->id(), 'field' => $path],
                );
            }

            if (! $this->fieldHasEmailRule($field)) {
                throw new NotificationConfigurationException(
                    "Notification rule [{$this->key}] answer recipient field [{$path}] must have an 'email' validation rule.",
                    context: ['rule_key' => $this->key, 'form_key' => $form->id(), 'field' => $path],
                );
            }
        }
    }

    /**
     * Assert that every notification rule on a form uses a unique key.
     *
     * @param  list<self>  $rules
     *
     * @throws NotificationConfigurationException
     */
    public static function assertUniqueRuleKeys(array $rules): void
    {
        $seen = [];
        foreach ($rules as $rule) {
            $key = $rule->getKey();
            if (isset($seen[$key])) {
                throw new NotificationConfigurationException("Duplicate notification rule key [{$key}] detected on form.");
            }
            $seen[$key] = true;
        }
    }

    public function getCombinedCondition(): ?Condition
    {
        if ($this->conditions === []) {
            return null;
        }

        if (count($this->conditions) === 1) {
            return $this->conditions[0];
        }

        return Condition::all($this->conditions);
    }

    /**
     * @return list<Closure(FormSubmission): bool>
     */
    public function getSubmissionPredicates(): array
    {
        return $this->submissionPredicates;
    }

    /**
     * @return list<NotificationTrigger>
     */
    public function getTriggers(): array
    {
        return $this->triggers !== [] ? $this->triggers : [NotificationTrigger::processed()];
    }

    public function matchesTrigger(NotificationTrigger $trigger): bool
    {
        foreach ($this->getTriggers() as $candidate) {
            if ($candidate->matches($trigger)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<Recipient>
     */
    public function getRecipients(): array
    {
        return $this->recipients;
    }

    /**
     * @return list<Recipient>
     */
    public function getCc(): array
    {
        return $this->cc;
    }

    /**
     * @return list<Recipient>
     */
    public function getBcc(): array
    {
        return $this->bcc;
    }

    public function getReplyTo(): ?Recipient
    {
        return $this->replyTo;
    }

    /**
     * @return list<string>|null
     */
    public function getChannels(): ?array
    {
        return $this->channels;
    }

    public function getSubject(): ?string
    {
        return $this->subject;
    }

    public function getIntro(): ?string
    {
        return $this->intro;
    }

    /**
     * @return list<string>
     */
    public function getLines(): array
    {
        return $this->lines;
    }

    public function getMarkdownView(): ?string
    {
        return $this->markdownView;
    }

    public function getBladeView(): ?string
    {
        return $this->bladeView;
    }

    public function getSlackBlocksBuilder(): ?Closure
    {
        return $this->slackBlocksBuilder;
    }

    public function getTeamsCardBuilder(): ?Closure
    {
        return $this->teamsCardBuilder;
    }

    public function includesSummary(): bool
    {
        return $this->includeSummary;
    }

    /**
     * @return list<string>|null
     */
    public function getSummaryOnly(): ?array
    {
        return $this->summaryOnly;
    }

    /**
     * @return list<string>
     */
    public function getSummaryExcept(): array
    {
        return $this->summaryExcept;
    }

    public function includesViewLink(): bool
    {
        return $this->includeViewLink;
    }

    public function includesEditLink(): bool
    {
        return $this->includeEditLink;
    }

    /**
     * @return list<string>
     */
    public function getRevealFields(): array
    {
        return $this->revealFields;
    }

    /**
     * @return list<Attachment>
     */
    public function getAttachments(): array
    {
        return $this->attachments;
    }

    public function getCategory(): string
    {
        return $this->category;
    }

    public function getDelay(): int|CarbonInterval|null
    {
        return $this->delay;
    }

    public function getQueue(): ?string
    {
        return $this->queue;
    }

    public function getLocale(): Closure|string|null
    {
        return $this->locale;
    }

    public function allowsAnswerRecipients(): bool
    {
        return $this->allowAnswerRecipients;
    }

    public function getMaxAnswerRecipientsPerSubmission(): int
    {
        return $this->maxAnswerRecipientsPerSubmission;
    }

    public function isOnlyOncePerSubmission(): bool
    {
        return $this->onlyOncePerSubmission;
    }

    public function requiresVerifiedEmail(): bool
    {
        return $this->requireVerifiedEmail;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @return array<string, FieldContract>
     */
    private function collectFields(array $nodes, ?string $prefix = null): array
    {
        $fields = [];

        foreach ($nodes as $node) {
            if ($node instanceof BlockBuilder) {
                $containerPath = $prefix !== null && $prefix !== '' ? $prefix.'.'.$node->getName() : $node->getName();
                foreach ($node->getBlocks() as $block) {
                    $fields = [...$fields, ...$this->collectFields($block->getSchema(), $containerPath.'.*.'.$node->getDataKey())];
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $containerPath = $prefix !== null && $prefix !== '' ? $prefix.'.'.$node->getName() : $node->getName();
                $fields = [...$fields, ...$this->collectFields([...$node->getChildren(), ...$node->getPivotSchema()], $containerPath.'.*')];

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? ($prefix !== null && $prefix !== '' ? $prefix.'.'.$groupPrefix : $groupPrefix)
                    : $prefix;
                $fields = [...$fields, ...$this->collectFields($node->getChildren(), $nextPrefix)];

                continue;
            }

            if ($node instanceof FieldContract) {
                $path = $prefix !== null && $prefix !== '' ? $prefix.'.'.$node->getName() : $node->getName();
                $fields[$path] = $node;
            }
        }

        return $fields;
    }

    private function fieldHasEmailRule(FieldContract $field): bool
    {
        if ($field->getComponent() === 'email') {
            return true;
        }

        foreach ($field->getRules([]) as $rule) {
            if ($rule instanceof Email) {
                return true;
            }

            if (! is_string($rule)) {
                continue;
            }

            foreach (explode('|', $rule) as $segment) {
                $name = strtolower(trim(explode(':', $segment, 2)[0]));
                if ($name === 'email') {
                    return true;
                }
            }
        }

        return false;
    }
}
