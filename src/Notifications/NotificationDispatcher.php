<?php

declare(strict_types=1);

namespace Eidos\Forms\Notifications;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterval;
use Closure;
use Eidos\Forms\Conditions\ConditionEvaluator;
use Eidos\Forms\Engine\EvaluationContext;
use Eidos\Forms\Events\NotificationQueued;
use Eidos\Forms\Events\NotificationSkipped;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Jobs\SendFormNotificationJob;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Notifications\Models\FormNotificationLog;
use Eidos\Forms\Notifications\Models\FormNotificationSuppression;
use Eidos\Forms\Resume\GuestResumeService;
use Eidos\Forms\Support\KeyDerivation;
use Eidos\Forms\Support\PathResolver;
use Eidos\Forms\Support\Redactor;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Evaluates matching `NotificationRule` instances after commit, dedupes via `form_notification_logs.dedupe_key`,
 * renders content immediately (so transient submissions remain safe), and dispatches encrypted queued jobs.
 */
final class NotificationDispatcher
{
    public const MAX_SLACK_SUMMARY_CHARS = 3000;

    private readonly Container $container;

    private readonly ConfigRepository $config;

    private ?Closure $recipientFilter = null;

    private ?Closure $mailerResolver = null;

    public function __construct(
        private readonly SuppressionList $suppressions,
        private readonly ConditionEvaluator $conditions,
        ?ConfigRepository $config = null,
        ?Container $container = null,
    ) {
        $this->container = $container ?? IlluminateContainer::getInstance();
        $this->config = $config ?? $this->container->make(ConfigRepository::class);
    }

    /**
     * Register a global recipient filter hook (e.g. `FormBuilder::notificationRecipientsUsing()`).
     *
     * @param  (Closure(iterable<Authenticatable|AnonymousRoute>, NotificationRule, FormSubmission, NotificationTriggerContext): iterable<Authenticatable|AnonymousRoute>)|null  $filter
     */
    public function setRecipientFilter(?Closure $filter): void
    {
        $this->recipientFilter = $filter;
    }

    /**
     * Register a per-tenant mailer resolver hook (e.g. `FormBuilder::mailerUsing()`).
     *
     * @param  (Closure(?string): ?string)|null  $resolver
     */
    public function setMailerResolver(?Closure $resolver): void
    {
        $this->mailerResolver = $resolver;
    }

    /**
     * Dispatch all matching notification rules for a submission lifecycle trigger.
     *
     * @param  list<NotificationRule>  $rules
     * @return list<FormNotificationLog>
     */
    public function dispatch(
        AbstractForm $form,
        FormSubmission $submission,
        NotificationTrigger $trigger,
        ?NotificationTriggerContext $context = null,
        array $rules = [],
    ): array {
        if ($this->config->get('form-builder.notifications.enabled', true) !== true) {
            return [];
        }

        if ($rules === []) {
            return [];
        }

        $triggerContext = $context ?? NotificationTriggerContext::forSubmission($submission, $trigger);
        $rawPayload = $submission->getAttribute('payload');
        /** @var array<string, mixed> $payload */
        $payload = is_array($rawPayload) ? $rawPayload : [];

        $rawDisplay = $submission->getAttribute('display_snapshot');
        /** @var array<string, mixed> $displaySnapshot */
        $displaySnapshot = is_array($rawDisplay) ? $rawDisplay : [];

        $logs = [];

        foreach ($rules as $rule) {
            if (! $rule->matchesTrigger($trigger)) {
                continue;
            }

            if (! $this->matchesRule($rule, $submission, $payload, $triggerContext)) {
                continue;
            }

            foreach ($this->dispatchRule($form, $submission, $rule, $triggerContext, $payload, $displaySnapshot) as $log) {
                $logs[] = $log;
            }
        }

        return $logs;
    }

    /**
     * Manually resend a previously logged notification row (creates a new log with `:resend:{n}` dedupe suffix).
     *
     * @throws FormBuilderException
     */
    public function resend(
        FormNotificationLog $log,
        AbstractForm $form,
        FormSubmission $submission,
        NotificationRule $rule,
        ?NotificationTriggerContext $context = null,
    ): FormNotificationLog {
        if ($log->channel === 'database') {
            throw new FormBuilderException(
                message: 'Database notifications cannot be resent.',
                errorCode: 'not_resendable',
                statusCode: 422,
                details: ['reason' => 'database_channel'],
            );
        }

        if ($submission->anonymised_at !== null) {
            throw new FormBuilderException(
                message: 'Notifications for erased submissions cannot be resent.',
                errorCode: 'not_resendable',
                statusCode: 422,
                details: ['reason' => 'submission_erased'],
            );
        }

        if ($this->suppressions->isHashSuppressed($log->recipient_hash, $log->category, $log->form_key, $log->tenant_id)) {
            throw new FormBuilderException(
                message: 'This recipient is currently suppressed and cannot receive this notification.',
                errorCode: 'suppressed',
                statusCode: 409,
                details: ['reason' => 'suppressed'],
            );
        }

        $resendCount = FormNotificationLog::query()
            ->withoutTenantScope()
            ->where('submission_id', $submission->id)
            ->where('form_key', $submission->form_key)
            ->where('rule_key', $rule->getKey())
            ->where('channel', $log->channel)
            ->where('recipient_hash', $log->recipient_hash)
            ->count();

        $trigger = NotificationTrigger::fromKey($log->trigger);
        $baseContext = $context ?? NotificationTriggerContext::forSubmission($submission, $trigger);
        $resendContext = new NotificationTriggerContext(
            trigger: $trigger,
            round: $baseContext->round,
            locale: $baseContext->locale,
            meta: $baseContext->meta,
            contextVariables: $baseContext->contextVariables,
            userVariables: $baseContext->userVariables,
            viewUrl: $baseContext->viewUrl,
            editUrl: $baseContext->editUrl,
            inboxUrl: $baseContext->inboxUrl,
            isResend: true,
            resendSequence: $resendCount + 1,
        );

        $rawPayload = $submission->getAttribute('payload');
        /** @var array<string, mixed> $payload */
        $payload = is_array($rawPayload) ? $rawPayload : [];

        $rawDisplay = $submission->getAttribute('display_snapshot');
        /** @var array<string, mixed> $displaySnapshot */
        $displaySnapshot = is_array($rawDisplay) ? $rawDisplay : [];

        $dispatched = $this->dispatchRule($form, $submission, $rule, $resendContext, $payload, $displaySnapshot, $log->channel, $log->recipient_hash);
        if ($dispatched === []) {
            throw new FormBuilderException(
                message: 'The original recipient could not be resolved for resend.',
                errorCode: 'not_resendable',
                statusCode: 422,
                details: ['reason' => 'recipient_unavailable'],
            );
        }

        return $dispatched[0];
    }

    public static function computeDedupeKey(
        string $ruleKey,
        string $triggerKey,
        string $submissionId,
        int|string $roundPart,
        string $channel,
        string $recipientHash,
        ?int $resendSequence = null,
    ): string {
        $base = implode('|', [
            $ruleKey,
            $triggerKey,
            $submissionId,
            (string) $roundPart,
            $channel,
            $recipientHash,
        ]);

        if ($resendSequence !== null && $resendSequence > 0) {
            $base .= ':resend:'.$resendSequence;
        }

        return hash('sha256', $base);
    }

    public static function hashRecipient(string $channel, string $identifier): string
    {
        if ($channel === 'mail') {
            return SuppressionList::hashEmail($identifier);
        }

        $key = KeyDerivation::deriveKey(KeyDerivation::INFO_BLIND_INDEX);

        return hash_hmac('sha256', strtolower(trim($channel)).':'.strtolower(trim($identifier)), $key);
    }

    public static function maskRouteDisplay(string $channel, string $identifier, ?string $name = null): string
    {
        return match ($channel) {
            'mail' => GuestResumeService::maskEmail($identifier),
            'slack' => str_starts_with($identifier, '#') ? $identifier : '#'.$identifier,
            'slack_webhook' => 'slack:'.$identifier,
            'teams' => 'teams:'.$identifier,
            default => $name !== null && trim($name) !== '' ? trim($name) : $channel.':'.$identifier,
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $displaySnapshot
     * @return list<FormNotificationLog>
     */
    private function dispatchRule(
        AbstractForm $form,
        FormSubmission $submission,
        NotificationRule $rule,
        NotificationTriggerContext $context,
        array $payload,
        array $displaySnapshot,
        ?string $onlyChannel = null,
        ?string $onlyRecipientHash = null,
    ): array {
        $resolvedTargets = $this->resolveRecipients($rule, $submission, $context);
        if ($this->recipientFilter !== null) {
            $filtered = ($this->recipientFilter)($resolvedTargets, $rule, $submission, $context);
            $nextTargets = [];
            if (is_iterable($filtered)) {
                foreach ($filtered as $item) {
                    if ($item instanceof Authenticatable || $item instanceof AnonymousRoute) {
                        $nextTargets[] = $item;
                    }
                }
            }
            $resolvedTargets = $nextTargets;
        }

        $ruleChannels = $rule->getChannels() ?? $this->defaultChannels();
        $triggerKey = $context->trigger->toKey();
        $roundPart = $rule->isOnlyOncePerSubmission() ? 'once' : $context->round;

        if ($resolvedTargets === []) {
            if ($onlyRecipientHash !== null) {
                return [];
            }

            $skipLog = $this->insertLogRow(
                submission: $submission,
                rule: $rule,
                triggerKey: $triggerKey,
                channel: '*',
                recipientHash: hash('sha256', ''),
                recipientDisplay: '—',
                status: FormNotificationLog::STATUS_SKIPPED,
                skipReason: FormNotificationLog::SKIP_NO_ADDRESS,
                dedupeKey: self::computeDedupeKey($rule->getKey(), $triggerKey, $submission->id, $roundPart, '*', hash('sha256', ''), $context->resendSequence),
            );

            if ($skipLog !== null) {
                Event::dispatch(new NotificationSkipped(
                    logId: $skipLog->id,
                    formKey: $skipLog->form_key,
                    submissionId: $skipLog->submission_id,
                    ruleKey: $skipLog->rule_key,
                    trigger: $skipLog->trigger,
                    channel: $skipLog->channel,
                    category: $skipLog->category,
                    skipReason: FormNotificationLog::SKIP_NO_ADDRESS,
                    tenantId: $skipLog->tenant_id,
                ));

                return [$skipLog];
            }

            return [];
        }

        $logs = [];
        $answerRecipientsUsed = 0;
        $maxAnswerRecipients = $rule->getMaxAnswerRecipientsPerSubmission();
        $ccEmails = $this->resolveStaticEmails($rule->getCc(), $submission, $rule, allowAnswerRecipient: false);
        $bccEmails = $this->resolveStaticEmails($rule->getBcc(), $submission, $rule, allowAnswerRecipient: false);
        $replyTo = $rule->getReplyTo() !== null
            ? $this->resolveSingleEmail($rule->getReplyTo(), $submission, $rule, allowAnswerRecipient: true)
            : null;
        $mailerName = $this->mailerResolver !== null ? ($this->mailerResolver)($submission->tenant_id) : null;
        $attachmentDescriptors = $this->buildAttachmentDescriptors($rule, $payload);

        foreach ($resolvedTargets as $target) {
            $channelsForTarget = $target instanceof AnonymousRoute
                ? [$target->channel]
                : $ruleChannels;

            foreach ($channelsForTarget as $channel) {
                if ($onlyChannel !== null && $channel !== $onlyChannel) {
                    continue;
                }

                $targetInfo = $this->describeTarget($target, $channel, $submission);
                if ($targetInfo === null) {
                    continue;
                }

                if ($onlyRecipientHash !== null && $targetInfo['hash'] !== $onlyRecipientHash) {
                    continue;
                }

                $dedupeKey = self::computeDedupeKey(
                    ruleKey: $rule->getKey(),
                    triggerKey: $triggerKey,
                    submissionId: $submission->id,
                    roundPart: $roundPart,
                    channel: $channel,
                    recipientHash: $targetInfo['hash'],
                    resendSequence: $context->resendSequence,
                );

                // Enforce verified-email requirement for receipts when configured.
                if ($rule->requiresVerifiedEmail() && $channel === 'mail' && ! $this->hasVerifiedEmail($submission, $targetInfo['rawEmail'])) {
                    $skipped = $this->insertLogRow(
                        submission: $submission,
                        rule: $rule,
                        triggerKey: $triggerKey,
                        channel: $channel,
                        recipientHash: $targetInfo['hash'],
                        recipientDisplay: $targetInfo['display'],
                        status: FormNotificationLog::STATUS_SKIPPED,
                        skipReason: FormNotificationLog::SKIP_UNVERIFIED_EMAIL,
                        dedupeKey: $dedupeKey,
                    );
                    if ($skipped !== null) {
                        Event::dispatch(new NotificationSkipped(
                            logId: $skipped->id,
                            formKey: $skipped->form_key,
                            submissionId: $skipped->submission_id,
                            ruleKey: $skipped->rule_key,
                            trigger: $skipped->trigger,
                            channel: $skipped->channel,
                            category: $skipped->category,
                            skipReason: FormNotificationLog::SKIP_UNVERIFIED_EMAIL,
                            tenantId: $skipped->tenant_id,
                        ));
                        $logs[] = $skipped;
                    }

                    continue;
                }

                // Cap answer-supplied recipients per submission (open-relay protection).
                if ($target instanceof AnonymousRoute && $target->isAnswerRecipient) {
                    if ($answerRecipientsUsed >= $maxAnswerRecipients) {
                        $skipped = $this->insertLogRow(
                            submission: $submission,
                            rule: $rule,
                            triggerKey: $triggerKey,
                            channel: $channel,
                            recipientHash: $targetInfo['hash'],
                            recipientDisplay: $targetInfo['display'],
                            status: FormNotificationLog::STATUS_SKIPPED,
                            skipReason: FormNotificationLog::SKIP_RATE_LIMITED,
                            dedupeKey: $dedupeKey,
                        );
                        if ($skipped !== null) {
                            Event::dispatch(new NotificationSkipped(
                                logId: $skipped->id,
                                formKey: $skipped->form_key,
                                submissionId: $skipped->submission_id,
                                ruleKey: $skipped->rule_key,
                                trigger: $skipped->trigger,
                                channel: $skipped->channel,
                                category: $skipped->category,
                                skipReason: FormNotificationLog::SKIP_RATE_LIMITED,
                                tenantId: $skipped->tenant_id,
                            ));
                            $logs[] = $skipped;
                        }

                        continue;
                    }
                    $answerRecipientsUsed++;
                }

                $log = $this->insertLogRow(
                    submission: $submission,
                    rule: $rule,
                    triggerKey: $triggerKey,
                    channel: $channel,
                    recipientHash: $targetInfo['hash'],
                    recipientDisplay: $targetInfo['display'],
                    status: FormNotificationLog::STATUS_QUEUED,
                    skipReason: null,
                    dedupeKey: $dedupeKey,
                );

                if ($log === null) {
                    continue;
                }

                $recipientUser = $target instanceof Authenticatable ? $target : null;
                $isStaff = $recipientUser !== null && ! $this->isSubmitterUser($recipientUser, $submission);
                $locale = $this->resolveLocale($rule, $submission, $context, $recipientUser);

                $rendered = $this->renderForChannel(
                    form: $form,
                    submission: $submission,
                    rule: $rule,
                    context: $context,
                    payload: $payload,
                    displaySnapshot: $displaySnapshot,
                    channel: $channel,
                    recipientUser: $recipientUser,
                    isStaff: $isStaff,
                    isAnswerRecipient: $target instanceof AnonymousRoute && $target->isAnswerRecipient,
                    locale: $locale,
                    mailerName: is_string($mailerName) && $mailerName !== '' ? $mailerName : null,
                    cc: $channel === 'mail' ? $ccEmails : [],
                    bcc: $channel === 'mail' ? $bccEmails : [],
                    replyTo: $channel === 'mail' ? $replyTo : null,
                    slackChannel: $channel === 'slack' && $target instanceof AnonymousRoute ? $target->route : null,
                    recipientHash: $targetInfo['hash'],
                );

                $job = new SendFormNotificationJob(
                    logId: $log->id,
                    formKey: $submission->form_key,
                    submissionId: $submission->id,
                    draftId: null,
                    tenantId: $submission->tenant_id,
                    channel: $channel,
                    category: $rule->getCategory(),
                    ruleKey: $rule->getKey(),
                    trigger: $triggerKey,
                    recipientKind: $targetInfo['kind'],
                    recipientHash: $targetInfo['hash'],
                    recipientRef: $targetInfo['ref'],
                    rendered: $rendered,
                    attachmentDescriptors: $channel === 'mail' ? $attachmentDescriptors : [],
                    isAnswerRecipient: $target instanceof AnonymousRoute && $target->isAnswerRecipient,
                );

                $queue = $rule->getQueue() ?? $this->nullableStringConfig('form-builder.notifications.queue');
                if ($queue !== null) {
                    $job->onQueue($queue);
                }

                $delay = $rule->getDelay();
                if ($delay instanceof CarbonInterval) {
                    $job->delay($delay);
                } elseif (is_int($delay) && $delay > 0) {
                    $job->delay($delay);
                }

                /** @var BusDispatcher $bus */
                $bus = $this->container->make(BusDispatcher::class);
                $bus->dispatch($job);

                Event::dispatch(new NotificationQueued(
                    logId: $log->id,
                    formKey: $log->form_key,
                    submissionId: $log->submission_id,
                    ruleKey: $log->rule_key,
                    trigger: $log->trigger,
                    channel: $log->channel,
                    category: $log->category,
                    tenantId: $log->tenant_id,
                ));

                $logs[] = $log;
            }
        }

        return $logs;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function matchesRule(
        NotificationRule $rule,
        FormSubmission $submission,
        array $payload,
        NotificationTriggerContext $context,
    ): bool {
        $condition = $rule->getCombinedCondition();
        if ($condition !== null) {
            $userVariables = $context->userVariables;
            if (! array_key_exists('authenticated', $userVariables)) {
                $userVariables['authenticated'] = false;
            }

            $evaluationContext = new EvaluationContext(
                state: $payload,
                variables: [
                    'context' => $context->contextVariables,
                    'user' => $userVariables,
                ],
                now: CarbonImmutable::now('UTC'),
            );

            if (! $this->conditions->evaluateV2($condition, $evaluationContext)) {
                return false;
            }
        }

        foreach ($rule->getSubmissionPredicates() as $predicate) {
            if (! (bool) $predicate($submission)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<Authenticatable|AnonymousRoute>
     */
    private function resolveRecipients(
        NotificationRule $rule,
        FormSubmission $submission,
        NotificationTriggerContext $context,
    ): array {
        $resolved = [];
        $rawPayload = $submission->getAttribute('payload');
        /** @var array<string, mixed> $payload */
        $payload = is_array($rawPayload) ? $rawPayload : [];

        foreach ($rule->getRecipients() as $recipient) {
            switch ($recipient->type) {
                case Recipient::TYPE_EMAIL:
                    if ($recipient->address !== null) {
                        $resolved[] = new AnonymousRoute('mail', $recipient->address, $recipient->name);
                    }
                    break;

                case Recipient::TYPE_USERS:
                    $users = $recipient->callback !== null
                        ? ($recipient->callback)($submission, $context)
                        : ($recipient->staticUsers ?? []);
                    if (is_iterable($users)) {
                        foreach ($users as $user) {
                            if ($user instanceof Authenticatable) {
                                $resolved[] = $user;
                            }
                        }
                    }
                    break;

                case Recipient::TYPE_USER:
                    if ($recipient->callback !== null) {
                        $user = ($recipient->callback)($submission, $context);
                        if ($user instanceof Authenticatable) {
                            $resolved[] = $user;
                        }
                    }
                    break;

                case Recipient::TYPE_ABILITY:
                    if ($recipient->callback !== null && $recipient->ability !== null) {
                        $candidates = ($recipient->callback)($submission, $context);
                        if (is_iterable($candidates)) {
                            foreach ($candidates as $candidate) {
                                if ($candidate instanceof Authenticatable && Gate::forUser($candidate)->allows($recipient->ability, $submission)) {
                                    $resolved[] = $candidate;
                                }
                            }
                        }
                    }
                    break;

                case Recipient::TYPE_SUBMITTER:
                    $submitter = $submission->submitter;
                    if ($submitter instanceof Authenticatable) {
                        $resolved[] = $submitter;
                    } elseif (is_string($submission->guest_email) && trim($submission->guest_email) !== '' && filter_var(trim($submission->guest_email), FILTER_VALIDATE_EMAIL) !== false) {
                        $resolved[] = new AnonymousRoute('mail', trim($submission->guest_email));
                    }
                    break;

                case Recipient::TYPE_FROM_FIELD:
                    if (! $rule->allowsAnswerRecipients()) {
                        break;
                    }
                    if ($recipient->fieldPath !== null) {
                        $candidate = PathResolver::resolve($payload, $recipient->fieldPath);
                        if (is_string($candidate)) {
                            $email = trim($candidate);
                            if ($email !== '' && preg_match('/[\r\n\0]/', $email) !== 1 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
                                $name = $recipient->namePath !== null ? PathResolver::resolve($payload, $recipient->namePath) : null;
                                $resolved[] = new AnonymousRoute(
                                    channel: 'mail',
                                    route: $email,
                                    name: is_string($name) && trim($name) !== '' ? trim($name) : null,
                                    isAnswerRecipient: true,
                                );
                            }
                        }
                    }
                    break;

                case Recipient::TYPE_STAGE_CANDIDATES:
                    $state = $submission->workflow_state;
                    $candidates = is_array($state) ? ($state['candidates'] ?? []) : [];
                    if (is_iterable($candidates)) {
                        foreach ($candidates as $candidate) {
                            if ($candidate instanceof Authenticatable) {
                                $resolved[] = $candidate;
                            } elseif (is_string($candidate) && filter_var(trim($candidate), FILTER_VALIDATE_EMAIL) !== false) {
                                $resolved[] = new AnonymousRoute('mail', trim($candidate));
                            }
                        }
                    }
                    break;

                case Recipient::TYPE_SLACK_WEBHOOK:
                    if ($recipient->routeKey !== null) {
                        $url = $this->config->get('form-builder.notifications.slack_webhooks.'.$recipient->routeKey);
                        if (is_string($url) && trim($url) !== '') {
                            $resolved[] = new AnonymousRoute('slack_webhook', '', routeKey: $recipient->routeKey);
                        }
                    }
                    break;

                case Recipient::TYPE_SLACK:
                    if ($recipient->address !== null) {
                        $resolved[] = new AnonymousRoute('slack', $recipient->address);
                    }
                    break;

                case Recipient::TYPE_TEAMS:
                    if ($recipient->routeKey !== null) {
                        $url = $this->config->get('form-builder.notifications.teams_webhooks.'.$recipient->routeKey);
                        if (is_string($url) && trim($url) !== '') {
                            $resolved[] = new AnonymousRoute('teams', '', routeKey: $recipient->routeKey);
                        }
                    }
                    break;

                case Recipient::TYPE_CUSTOM:
                    if ($recipient->resolver !== null) {
                        foreach ($recipient->resolver->resolve($submission, $context) as $entry) {
                            $resolved[] = $entry;
                        }
                    }
                    break;
            }
        }

        return $resolved;
    }

    /**
     * @return array{
     *     kind: 'anonymous'|'user',
     *     hash: string,
     *     display: string,
     *     ref: array<string, string|null>,
     *     rawEmail: string|null,
     * }|null
     */
    private function describeTarget(
        Authenticatable|AnonymousRoute $target,
        string $channel,
        FormSubmission $submission,
    ): ?array {
        if ($target instanceof AnonymousRoute) {
            if ($channel === 'slack_webhook' || $channel === 'teams') {
                $routeKey = $target->routeKey;
                $identifier = $routeKey !== null && $routeKey !== '' ? $routeKey : $target->route;
                if ($identifier === '') {
                    return null;
                }

                return [
                    'kind' => 'anonymous',
                    'hash' => self::hashRecipient($channel, $identifier),
                    'display' => $routeKey !== null && $routeKey !== ''
                        ? self::maskRouteDisplay($channel, $routeKey)
                        : $channel.':custom',
                    'ref' => [
                        'routeKey' => $routeKey,
                        'route' => $routeKey === null ? $target->route : null,
                        'name' => $target->name,
                    ],
                    'rawEmail' => null,
                ];
            }

            if ($target->route === '') {
                return null;
            }

            return [
                'kind' => 'anonymous',
                'hash' => self::hashRecipient($channel, $target->route),
                'display' => self::maskRouteDisplay($channel, $target->route, $target->name),
                'ref' => [
                    'routeKey' => $target->routeKey,
                    'route' => $target->route,
                    'name' => $target->name,
                ],
                'rawEmail' => $channel === 'mail' ? $target->route : null,
            ];
        }

        $authId = (string) $target->getAuthIdentifier();
        $userType = $target instanceof Model ? $target->getMorphClass() : $target::class;
        $email = $this->extractUserEmail($target);

        if ($channel === 'mail') {
            if ($email === null) {
                return null;
            }

            return [
                'kind' => 'user',
                'hash' => self::hashRecipient('mail', $email),
                'display' => GuestResumeService::maskEmail($email),
                'ref' => [
                    'userType' => $userType,
                    'userId' => $authId,
                ],
                'rawEmail' => $email,
            ];
        }

        return [
            'kind' => 'user',
            'hash' => self::hashRecipient($channel, $userType.':'.$authId),
            'display' => 'User #'.$authId,
            'ref' => [
                'userType' => $userType,
                'userId' => $authId,
            ],
            'rawEmail' => $email,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $displaySnapshot
     * @param  list<string>  $cc
     * @param  list<string>  $bcc
     * @param  array{address: string, name: string|null}|null  $replyTo
     * @return array<string, mixed>
     */
    private function renderForChannel(
        AbstractForm $form,
        FormSubmission $submission,
        NotificationRule $rule,
        NotificationTriggerContext $context,
        array $payload,
        array $displaySnapshot,
        string $channel,
        ?Authenticatable $recipientUser,
        bool $isStaff,
        bool $isAnswerRecipient,
        ?string $locale,
        ?string $mailerName,
        array $cc,
        array $bcc,
        ?array $replyTo,
        ?string $slackChannel,
        string $recipientHash,
    ): array {
        $sink = match ($channel) {
            'slack' => AnswerPipingRenderer::SINK_SLACK,
            default => AnswerPipingRenderer::SINK_PLAIN,
        };
        $preEscaped = ! in_array($channel, ['slack_webhook', 'teams'], true);

        $metadata = AnswerPipingRenderer::collectFieldMetadata($form, $recipientUser);
        $redactedPaths = $metadata['redacted'];
        if ($isAnswerRecipient) {
            $redactedPaths = array_values(array_unique([...$redactedPaths, ...$metadata['freeText']]));
        }

        $formLabel = Str::headline($form->id());
        $submissionVars = AnswerPipingRenderer::buildSubmissionVariables(
            submission: $submission,
            formLabel: $formLabel,
            viewUrl: $rule->includesViewLink() ? $context->viewUrl : null,
            editUrl: $rule->includesEditLink() ? $context->editUrl : null,
            inboxUrl: $context->inboxUrl,
            isStaffRecipient: $isStaff,
            locale: $locale,
        );

        $pipe = static fn (string $template, string $targetSink): string => AnswerPipingRenderer::render(
            template: $template,
            values: $payload,
            sink: $targetSink,
            submissionVars: $submissionVars,
            displaySnapshot: $displaySnapshot,
            redactedPaths: $redactedPaths,
            revealFields: $rule->getRevealFields(),
            contextVars: $context->contextVariables,
            userVars: $context->userVariables,
            isStaffRecipient: $isStaff,
            locale: $locale,
        );

        $subjectTemplate = $rule->getSubject() ?? "New submission: {$formLabel} ({{ \$submission.reference }})";
        $subject = AnswerPipingRenderer::sanitizeSingleLine($pipe($subjectTemplate, AnswerPipingRenderer::SINK_PLAIN));
        $intro = $rule->getIntro() !== null ? $pipe($rule->getIntro(), $sink) : null;
        $lines = array_map(static fn (string $line): string => $pipe($line, $sink), $rule->getLines());

        $summary = [];
        if ($rule->includesSummary()) {
            $summary = $this->buildSummary(
                payload: $payload,
                displaySnapshot: $displaySnapshot,
                labels: $metadata['labels'],
                redactedPaths: $redactedPaths,
                revealFields: $rule->getRevealFields(),
                only: $rule->getSummaryOnly(),
                except: $rule->getSummaryExcept(),
                sink: $sink,
                maxChars: $channel === 'slack_webhook' || $channel === 'slack' ? self::MAX_SLACK_SUMMARY_CHARS : null,
            );
        }

        $slackBlocks = null;
        if (($channel === 'slack_webhook' || $channel === 'slack') && $rule->getSlackBlocksBuilder() !== null) {
            $built = ($rule->getSlackBlocksBuilder())($submission, $payload, $context);
            if (is_array($built)) {
                $slackBlocks = array_values($built);
            }
        }

        $teamsCard = null;
        if ($channel === 'teams' && $rule->getTeamsCardBuilder() !== null) {
            $built = ($rule->getTeamsCardBuilder())($submission, $payload, $context);
            if (is_array($built)) {
                $teamsCard = $built;
            }
        }

        $mailFrom = $this->config->get('form-builder.notifications.mail.from');
        $fromAddress = is_array($mailFrom) && is_string($mailFrom['address'] ?? null)
            ? $mailFrom['address']
            : (is_string($mailFrom) ? $mailFrom : null);
        $fromName = is_array($mailFrom) && is_string($mailFrom['name'] ?? null) ? $mailFrom['name'] : null;

        $unsubscribeShowUrl = null;
        $unsubscribeOneClickUrl = null;
        if ($channel === 'mail' && $rule->getCategory() === FormNotificationLog::CATEGORY_REMINDER) {
            $unsubscribeShowUrl = $this->buildUnsubscribeUrl(
                $recipientHash,
                $submission->form_key,
                $submission->tenant_id,
                'form-builder.notifications.unsubscribe.show',
            );
            $unsubscribeOneClickUrl = $this->buildUnsubscribeUrl(
                $recipientHash,
                $submission->form_key,
                $submission->tenant_id,
                'form-builder.notifications.unsubscribe.one-click',
            );
        }

        return [
            'submissionReference' => $submission->reference,
            'subject' => $subject,
            'intro' => $intro,
            'lines' => $lines,
            'summary' => $summary,
            'markdownView' => $rule->getMarkdownView(),
            'bladeView' => $rule->getBladeView(),
            'viewUrl' => $rule->includesViewLink() ? $context->viewUrl : null,
            'editUrl' => $rule->includesEditLink() ? $context->editUrl : null,
            'inboxUrl' => $isStaff ? $context->inboxUrl : null,
            'unsubscribeUrl' => $unsubscribeShowUrl ?? $unsubscribeOneClickUrl,
            'unsubscribeOneClickUrl' => $unsubscribeOneClickUrl,
            'locale' => $locale,
            'mailer' => $mailerName,
            'fromAddress' => $fromAddress,
            'fromName' => $fromName,
            'replyToAddress' => $replyTo['address'] ?? null,
            'replyToName' => $replyTo['name'] ?? null,
            'cc' => $cc,
            'bcc' => $bcc,
            'slackBlocks' => $slackBlocks,
            'teamsCard' => $teamsCard,
            'slackChannel' => $slackChannel,
            'isReceipt' => $rule->getKey() === Receipt::RULE_KEY,
            'preEscaped' => $preEscaped,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $displaySnapshot
     * @param  array<string, string>  $labels
     * @param  list<string>  $redactedPaths
     * @param  list<string>  $revealFields
     * @param  list<string>|null  $only
     * @param  list<string>  $except
     * @return array<string, string>
     */
    private function buildSummary(
        array $payload,
        array $displaySnapshot,
        array $labels,
        array $redactedPaths,
        array $revealFields,
        ?array $only,
        array $except,
        string $sink,
        ?int $maxChars,
    ): array {
        $summary = [];
        $totalChars = 0;

        foreach ($labels as $path => $label) {
            if (str_contains($path, '*')) {
                continue;
            }
            if ($only !== null && ! in_array($path, $only, true)) {
                continue;
            }
            if (in_array($path, $except, true)) {
                continue;
            }

            $isRedacted = in_array($path, $redactedPaths, true) && ! in_array($path, $revealFields, true);
            $valueText = $isRedacted
                ? Redactor::MASK
                : AnswerPipingRenderer::render(
                    template: '{{ '.$path.' }}',
                    values: $payload,
                    sink: $sink,
                    displaySnapshot: $displaySnapshot,
                    redactedPaths: $redactedPaths,
                    revealFields: $revealFields,
                );

            if ($valueText === '') {
                $valueText = '—';
            }

            $entryLength = mb_strlen($label, 'UTF-8') + mb_strlen($valueText, 'UTF-8') + 4;
            if ($maxChars !== null && $totalChars + $entryLength > $maxChars) {
                $summary['…'] = 'Summary truncated. View in inbox for full details.';

                break;
            }

            $summary[$label] = $valueText;
            $totalChars += $entryLength;
        }

        return $summary;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<array<string, mixed>>
     */
    private function buildAttachmentDescriptors(NotificationRule $rule, array $payload): array
    {
        $descriptors = [];

        foreach ($rule->getAttachments() as $attachment) {
            if ($attachment->type === Attachment::TYPE_SUBMISSION_PDF) {
                $descriptors[] = [
                    'type' => Attachment::TYPE_SUBMISSION_PDF,
                    'filename' => $attachment->filename,
                    'isReceipt' => $rule->getKey() === Receipt::RULE_KEY,
                ];

                continue;
            }

            if ($attachment->type === Attachment::TYPE_UPLOADS) {
                foreach ($attachment->paths as $path) {
                    $value = PathResolver::resolve($payload, $path);
                    $descriptors[] = [
                        'type' => Attachment::TYPE_UPLOADS,
                        'path' => $path,
                        'value' => $this->normalizeUploadRefs($value),
                    ];
                }

                continue;
            }

            if ($attachment->type === Attachment::TYPE_DOCUMENT || $attachment->type === Attachment::TYPE_CERTIFICATE) {
                $descriptors[] = [
                    'type' => $attachment->type,
                    'templateKey' => $attachment->templateKey,
                    'envelopeKey' => $attachment->envelopeKey,
                ];
            }
        }

        return $descriptors;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function normalizeUploadRefs(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        if (isset($value['disk'], $value['path']) && is_string($value['disk']) && is_string($value['path'])) {
            return [$value];
        }

        $refs = [];
        foreach ($value as $item) {
            if (is_array($item) && isset($item['disk'], $item['path']) && is_string($item['disk']) && is_string($item['path'])) {
                $refs[] = $item;
            }
        }

        return $refs;
    }

    /**
     * @param  list<Recipient>  $recipients
     * @return list<string>
     */
    private function resolveStaticEmails(
        array $recipients,
        FormSubmission $submission,
        NotificationRule $rule,
        bool $allowAnswerRecipient = false,
    ): array {
        $emails = [];
        $rawPayload = $submission->getAttribute('payload');
        /** @var array<string, mixed> $payload */
        $payload = is_array($rawPayload) ? $rawPayload : [];

        foreach ($recipients as $recipient) {
            $email = match ($recipient->type) {
                Recipient::TYPE_EMAIL => $recipient->address,
                Recipient::TYPE_FROM_FIELD => $allowAnswerRecipient
                    && $rule->allowsAnswerRecipients()
                    && $recipient->fieldPath !== null
                    && is_string($val = PathResolver::resolve($payload, $recipient->fieldPath))
                        ? trim($val)
                        : null,
                default => null,
            };

            if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) !== false && preg_match('/[\r\n\0]/', $email) !== 1) {
                $emails[] = $email;
            }
        }

        return array_values(array_unique($emails));
    }

    /**
     * @return array{address: string, name: string|null}|null
     */
    private function resolveSingleEmail(
        Recipient $recipient,
        FormSubmission $submission,
        NotificationRule $rule,
        bool $allowAnswerRecipient = false,
    ): ?array {
        $emails = $this->resolveStaticEmails([$recipient], $submission, $rule, $allowAnswerRecipient);
        if ($emails === []) {
            return null;
        }

        return [
            'address' => $emails[0],
            'name' => $recipient->name,
        ];
    }

    private function insertLogRow(
        FormSubmission $submission,
        NotificationRule $rule,
        string $triggerKey,
        string $channel,
        string $recipientHash,
        string $recipientDisplay,
        string $status,
        ?string $skipReason,
        string $dedupeKey,
    ): ?FormNotificationLog {
        $id = (string) Str::ulid();
        $now = CarbonImmutable::now('UTC')->toDateTimeString();

        $inserted = FormNotificationLog::query()
            ->withoutTenantScope()
            ->toBase()
            ->insertOrIgnore([
                'id' => $id,
                'tenant_id' => $submission->tenant_id,
                'submission_id' => $submission->id,
                'form_key' => $submission->form_key,
                'rule_key' => $rule->getKey(),
                'trigger' => $triggerKey,
                'channel' => $channel,
                'recipient_hash' => $recipientHash,
                'recipient_display' => mb_substr($recipientDisplay, 0, 255, 'UTF-8'),
                'category' => $rule->getCategory(),
                'status' => $status,
                'skip_reason' => $skipReason,
                'attempts' => 0,
                'error' => null,
                'dedupe_key' => $dedupeKey,
                'sent_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

        if ($inserted === 0) {
            return null;
        }

        $log = FormNotificationLog::query()->withoutTenantScope()->find($id);

        return $log instanceof FormNotificationLog ? $log : null;
    }

    private function buildUnsubscribeUrl(
        string $recipientHash,
        string $formKey,
        ?string $tenantId,
        string $routeName = 'form-builder.notifications.unsubscribe.show',
    ): ?string {
        if (preg_match('/\A[a-f0-9]{64}\z/', $recipientHash) !== 1) {
            return null;
        }

        if (! $this->container->bound('router') || ! $this->container->bound('url')) {
            return null;
        }

        $router = $this->container->make('router');
        if (! $router->has($routeName)) {
            return null;
        }

        $trimmedFormKey = trim($formKey);
        $scope = $trimmedFormKey !== '' && strlen('form:'.$trimmedFormKey) <= SuppressionList::MAX_SCOPE_LENGTH
            ? 'form:'.$trimmedFormKey
            : FormNotificationSuppression::SCOPE_ALL;

        $params = [
            'email_hash' => $recipientHash,
            'scope' => $scope,
        ];

        if ($tenantId !== null && $tenantId !== '') {
            $params['tenant_id'] = $tenantId;
        }

        return URL::signedRoute($routeName, $params);
    }

    private function resolveLocale(
        NotificationRule $rule,
        FormSubmission $submission,
        NotificationTriggerContext $context,
        ?Authenticatable $recipientUser,
    ): ?string {
        $ruleLocale = $rule->getLocale();
        if ($ruleLocale instanceof Closure) {
            $computed = $ruleLocale($submission, $recipientUser, $context);

            return is_string($computed) && trim($computed) !== '' ? trim($computed) : null;
        }

        if (is_string($ruleLocale) && $ruleLocale !== '') {
            return $ruleLocale;
        }

        if ($recipientUser instanceof HasLocalePreference) {
            $preferred = $recipientUser->preferredLocale();
            if ($preferred !== '') {
                return $preferred;
            }
        }

        return $context->locale ?? $submission->locale;
    }

    private function isSubmitterUser(Authenticatable $user, FormSubmission $submission): bool
    {
        if ($submission->submitter_id === null || $submission->submitter_type === null) {
            return false;
        }

        $morph = $user instanceof Model ? $user->getMorphClass() : $user::class;

        return $morph === $submission->submitter_type && (string) $user->getAuthIdentifier() === $submission->submitter_id;
    }

    private function extractUserEmail(Authenticatable $user): ?string
    {
        $routeCallback = [$user, 'routeNotificationForMail'];
        if (is_callable($routeCallback)) {
            $routed = $routeCallback(null);
            if (is_string($routed) && filter_var(trim($routed), FILTER_VALIDATE_EMAIL) !== false) {
                return trim($routed);
            }
        }

        if ($user instanceof Model) {
            $email = $user->getAttribute('email');
            if (is_string($email) && filter_var(trim($email), FILTER_VALIDATE_EMAIL) !== false) {
                return trim($email);
            }
        }

        return null;
    }

    private function hasVerifiedEmail(FormSubmission $submission, ?string $email): bool
    {
        if ($email === null || $email === '') {
            return false;
        }

        $meta = $submission->meta;
        if (! is_array($meta)) {
            return false;
        }

        $verified = $meta['verified_emails'] ?? null;
        if (! is_array($verified)) {
            return false;
        }

        $normalized = mb_strtolower(trim($email), 'UTF-8');
        foreach ($verified as $item) {
            if (is_string($item) && mb_strtolower(trim($item), 'UTF-8') === $normalized) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function defaultChannels(): array
    {
        $raw = $this->config->get('form-builder.notifications.default_channels', ['mail']);
        if (! is_array($raw)) {
            return ['mail'];
        }

        $channels = [];
        foreach ($raw as $channel) {
            if (is_string($channel) && trim($channel) !== '') {
                $channels[] = trim($channel);
            }
        }

        return $channels !== [] ? $channels : ['mail'];
    }

    private function nullableStringConfig(string $key): ?string
    {
        $value = $this->config->get($key);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
