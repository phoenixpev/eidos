<?php

declare(strict_types=1);

namespace Eidos\Forms\Reminders;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeZone;
use Eidos\Forms\Drivers\Draft\DraftRecord;
use Eidos\Forms\Events\Reminders\DraftReminderSent;
use Eidos\Forms\Events\Reminders\DraftReminderSkipped;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Models\FormDraftReminder;
use Eidos\Forms\Notifications\Models\FormNotificationLog;
use Eidos\Forms\Notifications\Models\FormNotificationSuppression;
use Eidos\Forms\Notifications\NotificationDispatcher;
use Eidos\Forms\Notifications\SuppressionList;
use Eidos\Forms\Resume\GuestResumeService;
use Eidos\Forms\Resume\Models\FormGuestResume;
use Eidos\Forms\Resume\ResumeToken;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Mail\Factory as MailFactory;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Throwable;

/**
 * Evaluates abandoned database drafts per tenant inside `FormBuilderRegistry::withinTenant()`,
 * honors quiet hours, suppression lists, guest consent, and at-most-once `(draft_id, sequence)`
 * ledger rows before dispatching encrypted reminder mail.
 */
final class DraftReminderPlanner
{
    public const string RULE_KEY = '__draft_reminder';

    private const int QUIET_HOURS_EXPIRY_HOURS = 24;

    private readonly Container $container;

    private readonly ConfigRepository $config;

    /** @var (Closure(?string, string): bool)|null */
    private ?Closure $enabledResolver = null;

    /** @var (Closure(Authenticatable): ?string)|null */
    private ?Closure $timezoneResolver = null;

    /** @var (Closure(string, ?string): ?Authenticatable)|null */
    private ?Closure $userResolver = null;

    private bool $faking = false;

    /** @var list<array{draftId: string, formKey: string, sequence: int, tenantId: string|null, recipientHash: string}> */
    private array $recorded = [];

    public function __construct(
        private readonly FormBuilderRegistry $registry,
        private readonly SuppressionList $suppressions,
        private readonly GuestResumeService $resumes,
        private readonly ConnectionResolverInterface $db,
        ?ConfigRepository $config = null,
        ?Container $container = null,
    ) {
        $this->container = $container ?? IlluminateContainer::getInstance();
        $this->config = $config ?? $this->container->make(ConfigRepository::class);
    }

    /**
     * @param  (Closure(?string, string): bool)|null  $resolver
     */
    public function setEnabledResolver(?Closure $resolver): void
    {
        $this->enabledResolver = $resolver;
    }

    /**
     * @param  (Closure(Authenticatable): ?string)|null  $resolver
     */
    public function setTimezoneResolver(?Closure $resolver): void
    {
        $this->timezoneResolver = $resolver;
    }

    /**
     * @param  (Closure(string, ?string): ?Authenticatable)|null  $resolver
     */
    public function setUserResolver(?Closure $resolver): void
    {
        $this->userResolver = $resolver;
    }

    public function fake(bool $enabled = true): void
    {
        $this->faking = $enabled;
        if ($enabled) {
            $this->recorded = [];
        }
    }

    public function isFaking(): bool
    {
        return $this->faking;
    }

    /**
     * @return list<array{draftId: string, formKey: string, sequence: int, tenantId: string|null, recipientHash: string}>
     */
    public function recorded(): array
    {
        return $this->recorded;
    }

    /**
     * Process due draft reminders across active tenants (or a single filtered tenant).
     *
     * @return array{sent: int, skipped: int, failed: int, deferred: int, tenants: int}
     */
    public function run(
        ?string $tenantFilter = null,
        ?int $maxPerRun = null,
        bool $dryRun = false,
        ?CarbonImmutable $now = null,
    ): array {
        $referenceNow = ($now ?? CarbonImmutable::now('UTC'))->setTimezone('UTC');
        $stats = [
            'sent' => 0,
            'skipped' => 0,
            'failed' => 0,
            'deferred' => 0,
            'tenants' => 0,
        ];

        if ($this->config->get('form-builder.reminders.enabled', false) !== true) {
            return $stats;
        }

        $draftsTable = $this->draftsTable();
        $remindersTable = FormDraftReminder::configuredTable();
        if (! Schema::hasTable($draftsTable) || ! Schema::hasTable($remindersTable)) {
            return $stats;
        }

        // Cache optional notification log table check once per run.
        $hasNotificationLogTable = Schema::hasTable(FormNotificationLog::configuredTable());

        $configuredForms = $this->resolveFormsWithReminders($stats['failed']);
        if ($configuredForms === []) {
            return $stats;
        }

        $cap = $maxPerRun !== null && $maxPerRun > 0
            ? $maxPerRun
            : $this->positiveIntConfig('form-builder.reminders.max_per_run', 1000);
        $maxScanned = $this->positiveIntConfig('form-builder.reminders.max_scanned_per_run', max($cap * 5, 5000));
        $chunkSize = $this->positiveIntConfig('form-builder.reminders.chunk_size', 200);
        $defaultQuietHours = $this->defaultQuietHours();

        $tenants = $this->discoverTenants($draftsTable, array_keys($configuredForms), $tenantFilter, $referenceNow);
        $processed = 0;
        $scanned = 0;

        foreach ($tenants as $tenantId) {
            if ($processed >= $cap || $scanned >= $maxScanned) {
                break;
            }

            $stats['tenants']++;

            $this->registry->withinTenant($tenantId, function () use (
                $tenantId,
                $draftsTable,
                $configuredForms,
                $referenceNow,
                $chunkSize,
                $defaultQuietHours,
                $hasNotificationLogTable,
                $dryRun,
                $cap,
                $maxScanned,
                &$processed,
                &$scanned,
                &$stats,
            ): void {
                foreach ($configuredForms as $formKey => [$form, $reminderConfig]) {
                    if ($processed >= $cap || $scanned >= $maxScanned) {
                        return;
                    }

                    if ($this->enabledResolver !== null && ! ($this->enabledResolver)($tenantId, $formKey)) {
                        continue;
                    }

                    $earliestDueCutoff = $referenceNow->sub($reminderConfig->offsetForSequence(0))->toDateTimeString();
                    $selectColumns = [
                        'id',
                        'tenant_id',
                        'form_key',
                        'owner_key',
                        'subject_id',
                        'label',
                        'version',
                        'schema_hash',
                        'last_active_step',
                        'last_activity_at',
                        'expires_at',
                        'created_at',
                        'updated_at',
                        'client_timezone',
                        'resume_url',
                    ];
                    if ($reminderConfig->getStopWhen() !== null) {
                        $selectColumns[] = 'payload';
                    }

                    $lastId = '';
                    while ($processed < $cap && $scanned < $maxScanned) {
                        $query = $this->db->connection()
                            ->table($draftsTable)
                            ->where('form_key', $formKey)
                            ->whereNotNull('last_activity_at')
                            ->where('last_activity_at', '<=', $earliestDueCutoff)
                            ->where(static function ($expiry) use ($referenceNow): void {
                                $expiry->whereNull('expires_at')
                                    ->orWhere('expires_at', '>', $referenceNow->toDateTimeString());
                            })
                            ->orderBy('id')
                            ->limit($chunkSize);

                        if ($tenantId === null) {
                            $query->whereNull('tenant_id');
                        } else {
                            $query->where('tenant_id', $tenantId);
                        }

                        if ($lastId !== '') {
                            $query->where('id', '>', $lastId);
                        }

                        $rows = $query->get($selectColumns);
                        if ($rows->isEmpty()) {
                            break;
                        }

                        $prefetched = $this->prefetchChunkContext($rows->all(), $tenantId, $formKey);

                        foreach ($rows as $row) {
                            $rowId = property_exists($row, 'id') && is_string($row->id) ? $row->id : '';
                            if ($rowId !== '') {
                                $lastId = $rowId;
                            }

                            if ($processed >= $cap || $scanned >= $maxScanned) {
                                break;
                            }

                            $scanned++;

                            $outcome = $this->processDraftRow(
                                row: $row,
                                tenantId: $tenantId,
                                formKey: $formKey,
                                form: $form,
                                config: $reminderConfig,
                                draftsTable: $draftsTable,
                                now: $referenceNow,
                                defaultQuietHours: $defaultQuietHours,
                                prefetched: $prefetched,
                                hasNotificationLogTable: $hasNotificationLogTable,
                                dryRun: $dryRun,
                            );

                            if ($outcome !== null) {
                                $stats[$outcome]++;
                                if ($outcome !== 'deferred') {
                                    $processed++;
                                }
                            }
                        }

                        if ($rows->count() < $chunkSize) {
                            break;
                        }
                    }
                }
            });
        }

        $logContext = [
            'dry_run' => $dryRun,
            'has_tenant_filter' => $tenantFilter !== null && $tenantFilter !== '',
            'sent' => $stats['sent'],
            'skipped' => $stats['skipped'],
            'failed' => $stats['failed'],
            'deferred' => $stats['deferred'],
            'tenants' => $stats['tenants'],
            'scanned' => $scanned,
        ];

        if ($stats['failed'] > 0) {
            Log::error('form_builder.reminders.run_completed', $logContext);
        } else {
            Log::info('form_builder.reminders.run_completed', $logContext);
        }

        return $stats;
    }

    /**
     * Prefetch reminder consumed counts and guest resumes once per keyset chunk.
     *
     * @param  list<object>  $rows
     * @return array{counts: array<string, int>, resumes: array<string, FormGuestResume>}
     */
    private function prefetchChunkContext(array $rows, ?string $tenantId, string $formKey): array
    {
        $draftIds = [];
        $guestResumeIds = [];

        foreach ($rows as $row) {
            $draftId = property_exists($row, 'id') && is_string($row->id) ? $row->id : '';
            if ($draftId !== '') {
                $draftIds[] = $draftId;
            }

            $ownerKey = property_exists($row, 'owner_key') && is_string($row->owner_key) ? $row->owner_key : '';
            if (str_starts_with($ownerKey, GuestResumeService::OWNER_PREFIX)) {
                $resumeId = substr($ownerKey, strlen(GuestResumeService::OWNER_PREFIX));
                if ($resumeId !== '') {
                    $guestResumeIds[] = $resumeId;
                }
            }
        }

        $counts = [];
        if ($draftIds !== []) {
            $rawCounts = FormDraftReminder::query()
                ->forTenant($tenantId)
                ->whereIn('draft_id', array_values(array_unique($draftIds)))
                ->whereIn('status', [
                    FormDraftReminder::STATUS_SENDING,
                    FormDraftReminder::STATUS_SENT,
                    FormDraftReminder::STATUS_SKIPPED,
                    FormDraftReminder::STATUS_FAILED,
                ])
                ->selectRaw('draft_id, COUNT(*) as aggregate')
                ->groupBy('draft_id')
                ->pluck('aggregate', 'draft_id');

            foreach ($rawCounts as $draftId => $aggregate) {
                if (is_string($draftId)) {
                    $counts[$draftId] = is_int($aggregate) ? $aggregate : (is_numeric($aggregate) ? (int) $aggregate : 0);
                }
            }
        }

        /** @var array<string, FormGuestResume> $resumes */
        $resumes = [];
        if ($guestResumeIds !== []) {
            $records = FormGuestResume::query()
                ->forTenant($tenantId)
                ->where('form_key', $formKey)
                ->whereIn('id', array_values(array_unique($guestResumeIds)))
                ->get();

            foreach ($records as $record) {
                if ($record instanceof FormGuestResume) {
                    $resumes[$record->id] = $record;
                }
            }
        }

        return ['counts' => $counts, 'resumes' => $resumes];
    }

    /**
     * @param  array{counts: array<string, int>, resumes: array<string, FormGuestResume>}  $prefetched
     * @return 'sent'|'skipped'|'failed'|'deferred'|null
     */
    private function processDraftRow(
        object $row,
        ?string $tenantId,
        string $formKey,
        AbstractForm $form,
        DraftReminders $config,
        string $draftsTable,
        CarbonImmutable $now,
        ?QuietHours $defaultQuietHours,
        array $prefetched,
        bool $hasNotificationLogTable,
        bool $dryRun,
    ): ?string {
        $draftId = property_exists($row, 'id') && is_string($row->id) ? $row->id : '';
        $ownerKey = property_exists($row, 'owner_key') && is_string($row->owner_key) ? $row->owner_key : '';
        $lastActivityRaw = property_exists($row, 'last_activity_at') ? $row->last_activity_at : null;

        if ($draftId === '' || $ownerKey === '' || $lastActivityRaw === null) {
            return null;
        }

        $lastActivityAt = $this->parseUtc($lastActivityRaw);
        if ($lastActivityAt === null) {
            return null;
        }

        $consumedCount = $prefetched['counts'][$draftId] ?? 0;

        if ($consumedCount >= $config->getMax()) {
            return null;
        }

        $sequence = $consumedCount;
        $dueAt = $lastActivityAt->add($config->offsetForSequence($sequence));
        if ($dueAt->greaterThan($now)) {
            return null;
        }

        $isGuest = str_starts_with($ownerKey, GuestResumeService::OWNER_PREFIX);
        $guestResume = null;
        $user = null;
        $recipientEmail = null;
        $recipientTimezone = null;
        $guestResumeId = null;

        if ($isGuest) {
            $guestResumeId = substr($ownerKey, strlen(GuestResumeService::OWNER_PREFIX));
            $guestResume = $prefetched['resumes'][$guestResumeId] ?? null;

            if (! $guestResume instanceof FormGuestResume || ! $guestResume->isActive($now)) {
                return $this->recordSkip($tenantId, $formKey, $draftId, $guestResumeId !== '' ? $guestResumeId : null, hash('sha256', ''), $sequence, $dueAt, FormDraftReminder::SKIP_DRAFT_MISSING, $dryRun);
            }

            if ($config->requiresGuestConsent() && $guestResume->reminder_consent_at === null) {
                $rawEmail = $this->decryptEmail($guestResume, $formKey, $draftId);
                $emailHash = ($rawEmail !== null && $rawEmail !== '') ? SuppressionList::hashEmail($rawEmail) : str_repeat('0', 64);

                return $this->recordSkip($tenantId, $formKey, $draftId, $guestResume->id, $emailHash, $sequence, $dueAt, FormDraftReminder::SKIP_NO_CONSENT, $dryRun);
            }

            $recipientEmail = $this->decryptEmail($guestResume, $formKey, $draftId);
            if ($recipientEmail === null) {
                return 'failed';
            }
            $recipientTimezone = $guestResume->client_timezone;
        } else {
            if (! $config->includesAuthenticated()) {
                return null;
            }

            $user = $this->resolveAuthenticatedUser($ownerKey, $tenantId);
            $recipientEmail = $this->extractUserEmail($user);
            if ($user instanceof Authenticatable && $this->timezoneResolver !== null) {
                $resolvedTz = ($this->timezoneResolver)($user);
                if (is_string($resolvedTz) && trim($resolvedTz) !== '') {
                    $recipientTimezone = trim($resolvedTz);
                }
            }

            if ($recipientTimezone === null && property_exists($row, 'client_timezone') && is_string($row->client_timezone)) {
                $recipientTimezone = trim($row->client_timezone);
            }
        }

        if ($recipientEmail === null || $recipientEmail === '') {
            return null;
        }

        $recipientHash = SuppressionList::hashEmail($recipientEmail);

        if ($this->suppressions->isHashSuppressed($recipientHash, FormNotificationLog::CATEGORY_REMINDER, $formKey, $tenantId)) {
            return $this->recordSkip($tenantId, $formKey, $draftId, $guestResume?->id, $recipientHash, $sequence, $dueAt, FormDraftReminder::SKIP_SUPPRESSED, $dryRun);
        }

        if ($this->isFormClosed($form, $now)) {
            return $this->recordSkip($tenantId, $formKey, $draftId, $guestResume?->id, $recipientHash, $sequence, $dueAt, FormDraftReminder::SKIP_FORM_CLOSED, $dryRun);
        }

        $stopWhen = $config->getStopWhen();
        if ($stopWhen !== null) {
            $draftRecord = $this->hydrateDraftRecord($row, $lastActivityAt);
            if ($stopWhen($draftRecord)) {
                return $this->recordSkip($tenantId, $formKey, $draftId, $guestResume?->id, $recipientHash, $sequence, $dueAt, FormDraftReminder::SKIP_STOP_RULE, $dryRun);
            }
        }

        $effectiveTimezone = $this->resolveTimezone($recipientTimezone);
        $quietHours = $config->getQuietHours($defaultQuietHours);
        if ($quietHours !== null && $quietHours->isQuietAt($now, $effectiveTimezone)) {
            if ($dueAt->lessThan($now->subHours(self::QUIET_HOURS_EXPIRY_HOURS))) {
                return $this->recordSkip($tenantId, $formKey, $draftId, $guestResume?->id, $recipientHash, $sequence, $dueAt, FormDraftReminder::SKIP_QUIET_HOURS_EXPIRED, $dryRun);
            }

            return 'deferred';
        }

        if ($dryRun) {
            return 'sent';
        }

        $reminder = $this->claimReminderRow($tenantId, $formKey, $draftId, $guestResume?->id, $recipientHash, $sequence, $dueAt);
        if ($reminder === null) {
            return null;
        }

        // Re-verify draft still exists right before sending (submit-vs-reminder race guard).
        $stillExists = $this->db->connection()
            ->table($draftsTable)
            ->where('id', $draftId)
            ->exists();
        if (! $stillExists) {
            $reminder->status = FormDraftReminder::STATUS_SKIPPED;
            $reminder->skip_reason = FormDraftReminder::SKIP_DRAFT_MISSING;
            $reminder->save();

            Event::dispatch(new DraftReminderSkipped(
                reminderId: $reminder->id,
                formKey: $formKey,
                draftId: $draftId,
                sequence: $sequence,
                reason: FormDraftReminder::SKIP_DRAFT_MISSING,
                tenantId: $tenantId,
            ));

            return 'skipped';
        }

        try {
            $resumeUrl = $this->buildTargetUrl($formKey, $row, $guestResume, $now);
            $formLabel = Str::headline($formKey);
            $subject = $this->renderSubject($config->getSubject(), $formLabel, $formKey);
            $unsubscribeUrl = $this->buildUnsubscribeUrl($tenantId, $recipientHash, 'form:'.$formKey, oneClick: false);
            $oneClickUrl = $this->buildUnsubscribeUrl($tenantId, $recipientHash, 'form:'.$formKey, oneClick: true);

            if ($this->faking) {
                $this->recorded[] = [
                    'draftId' => $draftId,
                    'formKey' => $formKey,
                    'sequence' => $sequence,
                    'tenantId' => $tenantId,
                    'recipientHash' => $recipientHash,
                ];
            } else {
                /** @var MailFactory $mail */
                $mail = $this->container->make(MailFactory::class);
                $mailable = new DraftReminderMail(
                    formLabel: $formLabel,
                    resumeUrl: $resumeUrl,
                    expiresAt: $guestResume !== null ? $guestResume->expires_at : $this->parseUtc(property_exists($row, 'expires_at') ? $row->expires_at : null),
                    clientTimezone: $effectiveTimezone,
                    formKey: $formKey,
                    subject: $subject,
                    unsubscribeUrl: $unsubscribeUrl,
                    oneClickUnsubscribeUrl: $oneClickUrl,
                    viewName: $config->getView(),
                );
                $mail->to($recipientEmail)->queue($mailable);
            }

            $reminder->status = FormDraftReminder::STATUS_SENT;
            $reminder->sent_at = $now;
            $reminder->save();

            $this->logNotification($tenantId, $formKey, $draftId, $sequence, $recipientHash, $recipientEmail, FormNotificationLog::STATUS_SENT, null, $now, $hasNotificationLogTable);

            Event::dispatch(new DraftReminderSent(
                reminderId: $reminder->id,
                formKey: $formKey,
                draftId: $draftId,
                sequence: $sequence,
                sentAt: $now->toIso8601String(),
                tenantId: $tenantId,
            ));

            return 'sent';
        } catch (Throwable $exception) {
            $reminder->status = FormDraftReminder::STATUS_FAILED;
            $reminder->save();

            $this->logNotification(
                $tenantId,
                $formKey,
                $draftId,
                $sequence,
                $recipientHash,
                $recipientEmail,
                FormNotificationLog::STATUS_FAILED,
                'reminder_send_failed: '.$exception::class,
                $now,
                $hasNotificationLogTable,
            );

            Log::warning('form_builder.reminders.send_failed', [
                'reminder_id' => $reminder->id,
                'form_key' => $formKey,
                'draft_id' => $draftId,
                'sequence' => $sequence,
                'exception' => $exception::class,
            ]);

            return 'failed';
        }
    }

    /**
     * @return 'skipped'
     */
    private function recordSkip(
        ?string $tenantId,
        string $formKey,
        string $draftId,
        ?string $guestResumeId,
        string $recipientHash,
        int $sequence,
        CarbonImmutable $dueAt,
        string $reason,
        bool $dryRun,
    ): string {
        if ($dryRun) {
            return 'skipped';
        }

        $reminder = $this->claimReminderRow($tenantId, $formKey, $draftId, $guestResumeId, $recipientHash, $sequence, $dueAt, FormDraftReminder::STATUS_SKIPPED, $reason);
        if ($reminder !== null) {
            Event::dispatch(new DraftReminderSkipped(
                reminderId: $reminder->id,
                formKey: $formKey,
                draftId: $draftId,
                sequence: $sequence,
                reason: $reason,
                tenantId: $tenantId,
            ));
        }

        return 'skipped';
    }

    private function claimReminderRow(
        ?string $tenantId,
        string $formKey,
        string $draftId,
        ?string $guestResumeId,
        string $recipientHash,
        int $sequence,
        CarbonImmutable $dueAt,
        string $status = FormDraftReminder::STATUS_SENDING,
        ?string $skipReason = null,
    ): ?FormDraftReminder {
        $model = new FormDraftReminder;
        $model->fill([
            'tenant_id' => $tenantId,
            'form_key' => $formKey,
            'draft_id' => $draftId,
            'guest_resume_id' => $guestResumeId,
            'recipient_hash' => $recipientHash,
            'sequence' => $sequence,
            'status' => $status,
            'skip_reason' => $skipReason,
            'due_at' => $dueAt,
        ]);

        try {
            $model->save();

            return $model;
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    private function logNotification(
        ?string $tenantId,
        string $formKey,
        string $draftId,
        int $sequence,
        string $recipientHash,
        string $email,
        string $status,
        ?string $error,
        CarbonImmutable $now,
        bool $hasNotificationLogTable,
    ): void {
        if (! $hasNotificationLogTable) {
            return;
        }

        $dedupeKey = NotificationDispatcher::computeDedupeKey(
            ruleKey: self::RULE_KEY,
            triggerKey: 'draft_reminder:'.$sequence,
            submissionId: $draftId,
            roundPart: $sequence,
            channel: 'mail',
            recipientHash: $recipientHash,
        );

        $exists = FormNotificationLog::query()
            ->withoutTenantScope()
            ->where('dedupe_key', $dedupeKey)
            ->exists();
        if ($exists) {
            return;
        }

        try {
            $log = new FormNotificationLog;
            $log->fill([
                'tenant_id' => $tenantId,
                'submission_id' => null,
                'form_key' => $formKey,
                'rule_key' => self::RULE_KEY,
                'trigger' => 'draft_reminder:'.$sequence,
                'channel' => 'mail',
                'recipient_hash' => $recipientHash,
                'recipient_display' => GuestResumeService::maskEmail($email),
                'category' => FormNotificationLog::CATEGORY_REMINDER,
                'status' => $status,
                'attempts' => 1,
                'error' => $error,
                'dedupe_key' => $dedupeKey,
                'sent_at' => $status === FormNotificationLog::STATUS_SENT ? $now : null,
            ]);
            $log->save();
        } catch (UniqueConstraintViolationException) {
            // Idempotent across concurrent workers.
        }
    }

    private function buildTargetUrl(string $formKey, object $row, ?FormGuestResume $guestResume, CarbonImmutable $now): string
    {
        if ($guestResume instanceof FormGuestResume) {
            $token = ResumeToken::generate();
            $guestResume->selector = $token->selector;
            $guestResume->verifier_hash = $token->verifierHash;
            $guestResume->token_issued_at = $now;
            $guestResume->sends_count = $guestResume->sends_count + 1;
            $guestResume->last_sent_at = $now;
            $guestResume->save();

            return $this->resumes->buildResumeUrl($formKey, $token->raw());
        }

        $resumeUrl = property_exists($row, 'resume_url') && is_string($row->resume_url) ? trim($row->resume_url) : '';
        if ($resumeUrl !== '' && GuestResumeService::isValidReturnUrl($resumeUrl)) {
            return URL::to($resumeUrl);
        }

        return URL::to('/');
    }

    private function buildUnsubscribeUrl(?string $tenantId, string $emailHash, string $scope, bool $oneClick): string
    {
        $ttlDays = $this->positiveIntConfig('form-builder.reminders.unsubscribe.link_ttl_days', 90);
        $expiresAt = CarbonImmutable::now('UTC')->addDays($ttlDays);
        $payload = Crypt::encryptString(json_encode([
            'tenant' => $tenantId,
            'email_hash' => $emailHash,
            'scope' => $scope !== '' ? $scope : FormNotificationSuppression::SCOPE_ALL,
        ], JSON_THROW_ON_ERROR));

        $routeName = $oneClick
            ? 'form-builder.notifications.unsubscribe.one-click'
            : 'form-builder.notifications.unsubscribe';

        if ($this->container->bound('router') && $this->container->make('router')->has($routeName)) {
            return URL::temporarySignedRoute($routeName, $expiresAt, ['t' => $payload]);
        }

        $prefix = $this->config->get('form-builder.route_prefix', '_form-builder');
        $cleanPrefix = is_string($prefix) ? trim($prefix, '/') : '_form-builder';
        $path = '/'.$cleanPrefix.'/notifications/unsubscribe'.($oneClick ? '/one-click' : '');

        return URL::to($path).'?t='.rawurlencode($payload);
    }

    private function renderSubject(?string $template, string $formLabel, string $formKey): string
    {
        if ($template === null || $template === '') {
            return "You haven't finished your {$formLabel}";
        }

        return str_replace(
            ['{{ $submission.form_label }}', '{{$submission.form_label}}', '{{ $submission.form_key }}'],
            [$formLabel, $formLabel, $formKey],
            $template,
        );
    }

    /**
     * @return array<string, array{0: AbstractForm, 1: DraftReminders}>
     */
    private function resolveFormsWithReminders(int &$failedCount): array
    {
        $forms = [];
        $registered = $this->registry->all();

        foreach ($registered as $formKey => $formClass) {
            if (! class_exists($formClass)) {
                continue;
            }

            try {
                $form = $this->registry->resolve($formKey);
                $config = $form->getConfig();
                $reminderConfig = $this->resolveDraftRemindersConfig($config);
                if ($reminderConfig === null) {
                    continue;
                }

                DraftReminders::assertSupportedDraftDriver($config->getDraftDriver());
                $forms[$formKey] = [$form, $reminderConfig];
            } catch (Throwable $exception) {
                $failedCount++;
                Log::warning('form_builder.reminders.form_resolve_failed', [
                    'form_key' => $formKey,
                    'exception' => $exception::class,
                ]);

                continue;
            }
        }

        return $forms;
    }

    private function resolveDraftRemindersConfig(object $config): ?DraftReminders
    {
        if (! method_exists($config, 'getDraftReminders')) {
            return null;
        }

        $reminderConfig = $config->getDraftReminders();

        return $reminderConfig instanceof DraftReminders ? $reminderConfig : null;
    }

    /**
     * @param  list<string>  $formKeys
     * @return list<string|null>
     */
    private function discoverTenants(string $draftsTable, array $formKeys, ?string $tenantFilter, CarbonImmutable $now): array
    {
        if ($tenantFilter !== null) {
            return [TenantContext::normalize($tenantFilter)];
        }

        $rows = $this->db->connection()
            ->table($draftsTable)
            ->select('tenant_id')
            ->distinct()
            ->whereIn('form_key', $formKeys)
            ->whereNotNull('last_activity_at')
            ->where(static function ($expiry) use ($now): void {
                $expiry->whereNull('expires_at')
                    ->orWhere('expires_at', '>', $now->toDateTimeString());
            })
            ->get();

        $tenants = [];
        $seen = [];
        foreach ($rows as $row) {
            $raw = property_exists($row, 'tenant_id') ? $row->tenant_id : null;
            $normalized = is_string($raw) && trim($raw) !== '' ? trim($raw) : null;
            $key = $normalized ?? '__null__';
            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $tenants[] = $normalized;
            }
        }

        return $tenants;
    }

    private function resolveAuthenticatedUser(string $ownerKey, ?string $tenantId): ?Authenticatable
    {
        if ($this->userResolver !== null) {
            return ($this->userResolver)($ownerKey, $tenantId);
        }

        if (! str_starts_with($ownerKey, 'user:')) {
            return null;
        }

        $userId = substr($ownerKey, 5);
        if ($userId === '') {
            return null;
        }

        $providerModel = $this->config->get('auth.providers.users.model');
        if (! is_string($providerModel) || ! class_exists($providerModel) || ! is_subclass_of($providerModel, Model::class)) {
            return null;
        }

        $user = $providerModel::query()->find($userId);

        return $user instanceof Authenticatable ? $user : null;
    }

    private function extractUserEmail(?Authenticatable $user): ?string
    {
        if (! $user instanceof Authenticatable) {
            return null;
        }

        $raw = $user instanceof Model ? $user->getAttribute('email') : null;
        if (! is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);

        return $trimmed !== '' && filter_var($trimmed, FILTER_VALIDATE_EMAIL) !== false ? $trimmed : null;
    }

    private function decryptEmail(FormGuestResume $resume, string $formKey, string $draftId): ?string
    {
        try {
            $raw = $resume->getAttribute('email');

            return is_string($raw) ? trim($raw) : '';
        } catch (Throwable $exception) {
            Log::warning('form_builder.reminders.email_decrypt_failed', [
                'form_key' => $formKey,
                'draft_id' => $draftId,
                'guest_resume_id' => $resume->id,
                'exception' => $exception::class,
            ]);

            return null;
        }
    }

    private function isFormClosed(AbstractForm $form, CarbonImmutable $referenceNow): bool
    {
        return $this->isConfigClosed($form->getConfig(), $referenceNow);
    }

    private function isConfigClosed(object $config, CarbonImmutable $referenceNow): bool
    {
        if (method_exists($config, 'getAvailabilityConfig')) {
            $availability = $config->getAvailabilityConfig();
            if (is_object($availability)) {
                if (property_exists($availability, 'opensAt') && $availability->opensAt instanceof \DateTimeInterface && $referenceNow->lessThan($availability->opensAt)) {
                    return true;
                }
                if (property_exists($availability, 'closesAt') && $availability->closesAt instanceof \DateTimeInterface && $referenceNow->greaterThan($availability->closesAt)) {
                    return true;
                }
            }
        }

        if (! method_exists($config, 'getAvailability')) {
            return false;
        }

        $availability = $config->getAvailability();
        if (! is_object($availability) || ! method_exists($availability, 'isOpen')) {
            return false;
        }

        return ! (bool) $availability->isOpen();
    }

    private function resolveTimezone(?string $candidate): string
    {
        $identifiers = DateTimeZone::listIdentifiers();
        $candidates = [
            $candidate,
            $this->config->get('form-builder.reminders.default_timezone'),
            $this->config->get('app.timezone', 'UTC'),
            'UTC',
        ];

        foreach ($candidates as $zone) {
            if (is_string($zone)) {
                $trimmed = trim($zone);
                if ($trimmed !== '' && in_array($trimmed, $identifiers, true)) {
                    return $trimmed;
                }
            }
        }

        return 'UTC';
    }

    private function defaultQuietHours(): ?QuietHours
    {
        $raw = $this->config->get('form-builder.reminders.quiet_hours', ['from' => '21:00', 'to' => '08:00']);
        if (! is_array($raw)) {
            return null;
        }

        /** @var array{from?: mixed, to?: mixed} $raw */
        return QuietHours::fromConfig($raw);
    }

    private function hydrateDraftRecord(object $row, CarbonImmutable $lastActivityAt): DraftRecord
    {
        $rawPayload = property_exists($row, 'payload') ? $row->payload : '{}';
        $decoded = is_string($rawPayload) ? json_decode($rawPayload, true) : $rawPayload;
        /** @var array<string, mixed> $payload */
        $payload = is_array($decoded) ? $decoded : [];

        return new DraftRecord(
            id: property_exists($row, 'id') && is_string($row->id) ? $row->id : '',
            formKey: property_exists($row, 'form_key') && is_string($row->form_key) ? $row->form_key : '',
            ownerKey: property_exists($row, 'owner_key') && is_string($row->owner_key) ? $row->owner_key : '',
            subjectId: property_exists($row, 'subject_id') && is_string($row->subject_id) ? $row->subject_id : null,
            tenantId: property_exists($row, 'tenant_id') && is_string($row->tenant_id) ? $row->tenant_id : null,
            label: property_exists($row, 'label') && is_string($row->label) ? $row->label : null,
            version: property_exists($row, 'version') && is_numeric($row->version) ? (int) $row->version : 1,
            schemaHash: property_exists($row, 'schema_hash') && is_string($row->schema_hash) ? $row->schema_hash : null,
            lastActiveStep: property_exists($row, 'last_active_step') && is_string($row->last_active_step) ? $row->last_active_step : null,
            payload: $payload,
            expiresAt: $this->parseUtc(property_exists($row, 'expires_at') ? $row->expires_at : null),
            createdAt: $this->parseUtc(property_exists($row, 'created_at') ? $row->created_at : null) ?? $lastActivityAt,
            updatedAt: $this->parseUtc(property_exists($row, 'updated_at') ? $row->updated_at : null) ?? $lastActivityAt,
        );
    }

    private function parseUtc(mixed $value): ?CarbonImmutable
    {
        if ($value instanceof CarbonImmutable) {
            return $value->setTimezone('UTC');
        }

        if (is_string($value) && trim($value) !== '') {
            try {
                return CarbonImmutable::parse($value, 'UTC')->setTimezone('UTC');
            } catch (Throwable) {
                return null;
            }
        }

        return null;
    }

    private function draftsTable(): string
    {
        $configured = $this->config->get('form-builder.drafts.table', 'form_drafts');

        return is_string($configured) && trim($configured) !== '' ? trim($configured) : 'form_drafts';
    }

    private function positiveIntConfig(string $key, int $default): int
    {
        $raw = $this->config->get($key, $default);
        if (is_int($raw) && $raw > 0) {
            return $raw;
        }

        if (is_numeric($raw) && (int) $raw > 0) {
            return (int) $raw;
        }

        return $default;
    }
}
