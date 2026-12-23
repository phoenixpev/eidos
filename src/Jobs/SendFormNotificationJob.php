<?php

declare(strict_types=1);

namespace Eidos\Forms\Jobs;

use Carbon\CarbonImmutable;
use Eidos\Forms\Enums\TempUploadStatus;
use Eidos\Forms\Events\NotificationFailed;
use Eidos\Forms\Events\NotificationSent;
use Eidos\Forms\Events\NotificationSkipped;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Models\TempUpload;
use Eidos\Forms\Notifications\Attachment;
use Eidos\Forms\Notifications\FormSubmissionNotification;
use Eidos\Forms\Notifications\Models\FormNotificationLog;
use Eidos\Forms\Notifications\Receipt;
use Eidos\Forms\Notifications\ReceiptPdfRenderer;
use Eidos\Forms\Notifications\SuppressionList;
use Eidos\Forms\Support\ScopeHash;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Notifications\Dispatcher as NotificationChannelDispatcher;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Mail\Attachment as MailAttachment;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use ReflectionObject;
use Throwable;

/**
 * Encrypted queued job that delivers a single rendered form notification.
 *
 * Re-verifies submission/draft existence, non-erasure (`anonymised_at === null`),
 * suppression status, and per-address rate limits immediately prior to sending.
 */
final class SendFormNotificationJob implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300, 900];

    public int $timeout = 60;

    /**
     * @param  array<string, string|null>  $recipientRef
     * @param  array<string, mixed>  $rendered
     * @param  list<array<string, mixed>>  $attachmentDescriptors
     */
    public function __construct(
        public readonly string $logId,
        public readonly string $formKey,
        public readonly ?string $submissionId,
        public readonly ?string $draftId,
        public readonly ?string $tenantId,
        public readonly string $channel,
        public readonly string $category,
        public readonly string $ruleKey,
        public readonly string $trigger,
        public readonly string $recipientKind,
        public readonly string $recipientHash,
        public readonly array $recipientRef,
        public readonly array $rendered,
        public readonly array $attachmentDescriptors = [],
        public readonly bool $isAnswerRecipient = false,
    ) {}

    public function handle(
        Container $container,
        ConfigRepository $config,
        SuppressionList $suppressions,
        ReceiptPdfRenderer $pdfRenderer,
        NotificationChannelDispatcher $notifier,
        ConnectionResolverInterface $db,
    ): void {
        $log = $this->findLog();
        if ($log === null) {
            return;
        }

        if (in_array($log->status, [FormNotificationLog::STATUS_SENT, FormNotificationLog::STATUS_SKIPPED], true)) {
            return;
        }

        $attempt = max($log->attempts + 1, $this->attempts());
        $log->attempts = $attempt;
        $log->save();

        $submission = null;
        if ($this->submissionId !== null && $this->submissionId !== '') {
            $submission = $this->findSubmission($this->submissionId);
            if ($submission === null || $submission->trashed()) {
                $this->markSkipped($log, FormNotificationLog::SKIP_SUBMISSION_DELETED);

                return;
            }

            if ($submission->anonymised_at !== null) {
                $this->markSkipped($log, FormNotificationLog::SKIP_SUBMISSION_ERASED);

                return;
            }
        } elseif ($this->draftId !== null && $this->draftId !== '') {
            if (! $this->draftExists($db, $config, $this->draftId)) {
                $this->markSkipped($log, FormNotificationLog::SKIP_DRAFT_DELETED);

                return;
            }
        }

        if ($suppressions->isHashSuppressed($this->recipientHash, $this->category, $this->formKey, $this->tenantId)) {
            $this->markSkipped($log, FormNotificationLog::SKIP_SUPPRESSED);

            return;
        }

        if ($this->isRateLimited($container, $config)) {
            $this->markSkipped($log, FormNotificationLog::SKIP_RATE_LIMITED);

            return;
        }

        $notifiable = $this->resolveNotifiable($config);
        if ($notifiable === null) {
            $this->markSkipped($log, FormNotificationLog::SKIP_NO_ADDRESS);

            return;
        }

        $isFinalAttempt = $attempt >= $this->tries;
        $attachmentsResult = $this->resolveAttachments($container, $config, $pdfRenderer, $submission, $isFinalAttempt);

        $notification = $this->buildNotification(
            mailAttachments: $attachmentsResult['attachments'],
            pdfFallbackNotice: $attachmentsResult['pdfFallbackNotice'],
            attachmentNotes: $attachmentsResult['notes'],
        );

        try {
            $notifier->sendNow($notifiable, $notification, [$this->channel]);
        } catch (Throwable $exception) {
            $log->error = $this->sanitizeError($exception);
            $log->save();

            $retryAfter = $this->extractRetryAfter($exception);
            if ($retryAfter !== null && ! $isFinalAttempt && $this->job !== null) {
                $this->release($retryAfter);

                return;
            }

            throw $exception;
        }

        $this->recordRateLimitHit($container, $config);

        $sentAt = CarbonImmutable::now('UTC');
        $log->status = FormNotificationLog::STATUS_SENT;
        $log->sent_at = $sentAt;
        $log->skip_reason = null;
        $log->error = $attachmentsResult['logNote'];
        $log->save();

        Event::dispatch(new NotificationSent(
            logId: $log->id,
            formKey: $log->form_key,
            submissionId: $log->submission_id,
            ruleKey: $log->rule_key,
            trigger: $log->trigger,
            channel: $log->channel,
            category: $log->category,
            attempts: $log->attempts,
            sentAt: $sentAt->toIso8601String(),
            tenantId: $log->tenant_id,
        ));
    }

    public function failed(?Throwable $exception): void
    {
        $log = $this->findLog();
        if ($log === null) {
            return;
        }

        if (in_array($log->status, [FormNotificationLog::STATUS_SENT, FormNotificationLog::STATUS_SKIPPED], true)) {
            return;
        }

        $log->status = FormNotificationLog::STATUS_FAILED;
        $log->error = $exception !== null ? $this->sanitizeError($exception) : 'Notification delivery failed.';
        $log->save();

        Event::dispatch(new NotificationFailed(
            logId: $log->id,
            formKey: $log->form_key,
            submissionId: $log->submission_id,
            ruleKey: $log->rule_key,
            trigger: $log->trigger,
            channel: $log->channel,
            category: $log->category,
            attempts: $log->attempts,
            errorClass: $exception !== null ? $exception::class : null,
            errorCode: 'delivery_failed',
            tenantId: $log->tenant_id,
        ));
    }

    private function findLog(): ?FormNotificationLog
    {
        $query = FormNotificationLog::query()
            ->withoutTenantScope()
            ->where('id', $this->logId);

        if ($this->tenantId === null) {
            $query->whereNull('tenant_id');
        } else {
            $query->where('tenant_id', $this->tenantId);
        }

        $log = $query->first();

        return $log instanceof FormNotificationLog ? $log : null;
    }

    private function findSubmission(string $submissionId): ?FormSubmission
    {
        $query = FormSubmission::query()
            ->withTransient()
            ->withTrashed()
            ->withoutTenantScope()
            ->where('id', $submissionId);

        if ($this->tenantId === null) {
            $query->whereNull('tenant_id');
        } else {
            $query->where('tenant_id', $this->tenantId);
        }

        $submission = $query->first();

        return $submission instanceof FormSubmission ? $submission : null;
    }

    private function draftExists(ConnectionResolverInterface $db, ConfigRepository $config, string $draftId): bool
    {
        $table = $config->get('form-builder.drafts.table', 'form_drafts');
        $tableName = is_string($table) && trim($table) !== '' ? trim($table) : 'form_drafts';

        $query = $db->connection()->table($tableName)->where('id', $draftId);
        if ($this->tenantId === null) {
            $query->whereNull('tenant_id');
        } else {
            $query->where('tenant_id', $this->tenantId);
        }

        return $query->exists();
    }

    private function markSkipped(FormNotificationLog $log, string $reason): void
    {
        $log->status = FormNotificationLog::STATUS_SKIPPED;
        $log->skip_reason = $reason;
        $log->save();

        Event::dispatch(new NotificationSkipped(
            logId: $log->id,
            formKey: $log->form_key,
            submissionId: $log->submission_id,
            ruleKey: $log->rule_key,
            trigger: $log->trigger,
            channel: $log->channel,
            category: $log->category,
            skipReason: $reason,
            tenantId: $log->tenant_id,
        ));
    }

    private function resolveNotifiable(ConfigRepository $config): Authenticatable|AnonymousNotifiable|null
    {
        if ($this->recipientKind === 'user') {
            $userType = $this->recipientRef['userType'] ?? null;
            $userId = $this->recipientRef['userId'] ?? null;
            if (! is_string($userType) || $userType === '' || ! is_string($userId) || $userId === '') {
                return null;
            }

            $modelClass = Relation::getMorphedModel($userType) ?? $userType;
            if (! class_exists($modelClass) || ! is_subclass_of($modelClass, Model::class)) {
                return null;
            }

            /** @var Model $model */
            $model = new $modelClass;
            $user = $model->newQuery()->find($userId);

            return $user instanceof Authenticatable ? $user : null;
        }

        if ($this->channel === 'slack_webhook' || $this->channel === 'teams') {
            $routeKey = $this->recipientRef['routeKey'] ?? null;
            $configKey = $this->channel === 'slack_webhook'
                ? 'form-builder.notifications.slack_webhooks.'
                : 'form-builder.notifications.teams_webhooks.';

            $url = is_string($routeKey) && $routeKey !== ''
                ? $config->get($configKey.$routeKey)
                : ($this->recipientRef['route'] ?? null);

            if (! is_string($url) || trim($url) === '') {
                return null;
            }

            return (new AnonymousNotifiable)->route($this->channel, trim($url));
        }

        $route = $this->recipientRef['route'] ?? null;
        if (! is_string($route) || trim($route) === '') {
            return null;
        }

        return (new AnonymousNotifiable)->route($this->channel, trim($route));
    }

    /**
     * @return array{
     *     attachments: list<MailAttachment>,
     *     pdfFallbackNotice: string|null,
     *     notes: list<string>,
     *     logNote: string|null,
     * }
     */
    private function resolveAttachments(
        Container $container,
        ConfigRepository $config,
        ReceiptPdfRenderer $pdfRenderer,
        ?FormSubmission $submission,
        bool $isFinalAttempt,
    ): array {
        $attachments = [];
        $pdfFallbackNotice = null;
        $notes = [];
        $logNotes = [];
        $totalBytes = 0;

        $maxTotalMbRaw = $config->get('form-builder.notifications.mail.attachments.max_total_mb', 20);
        $maxTotalMb = is_int($maxTotalMbRaw) && $maxTotalMbRaw > 0
            ? $maxTotalMbRaw
            : (is_numeric($maxTotalMbRaw) && (int) $maxTotalMbRaw > 0 ? (int) $maxTotalMbRaw : 20);
        $maxTotalBytes = $maxTotalMb * 1024 * 1024;
        $scanEnabled = $config->get('form-builder.file_scanning.enabled', false) === true;

        foreach ($this->attachmentDescriptors as $descriptor) {
            $type = $descriptor['type'] ?? '';

            if ($type === Attachment::TYPE_SUBMISSION_PDF && $submission !== null) {
                try {
                    $form = $this->resolveForm($container, $submission);
                    $pattern = isset($descriptor['filename']) && is_string($descriptor['filename'])
                        ? $descriptor['filename']
                        : null;
                    $result = $pdfRenderer->render($form, $submission, $pattern);

                    if ($result['tooLarge']) {
                        $notes[] = 'Your PDF copy exceeded the email attachment size limit; please view it online.';
                        $logNotes[] = 'pdf_exceeded_max_mb';

                        continue;
                    }

                    $bytesLength = strlen($result['bytes']);
                    if ($totalBytes + $bytesLength > $maxTotalBytes) {
                        $notes[] = 'Your PDF copy exceeded the total email attachment size limit; please view it online.';
                        $logNotes[] = 'attachments_exceeded_max_total_mb';

                        continue;
                    }

                    $attachments[] = MailAttachment::fromData(
                        static fn (): string => $result['bytes'],
                        $result['filename'],
                    )->withMime('application/pdf');
                    $totalBytes += $bytesLength;
                } catch (Throwable $exception) {
                    if (! $isFinalAttempt) {
                        throw $exception;
                    }

                    $pdfFallbackNotice = 'Your PDF copy could not be generated; you can view your submission online.';
                    $logNotes[] = 'pdf_generation_failed:'.$exception::class;
                }

                continue;
            }

            if ($type === Attachment::TYPE_UPLOADS) {
                $refs = $descriptor['value'] ?? [];
                if (! is_array($refs)) {
                    continue;
                }

                foreach ($refs as $ref) {
                    if (! is_array($ref)) {
                        continue;
                    }

                    $disk = $ref['disk'] ?? null;
                    $path = $ref['path'] ?? null;
                    if (! is_string($disk) || $disk === '' || ! is_string($path) || $path === '') {
                        continue;
                    }

                    if (! $this->isDiskAllowed($config, $disk)) {
                        $notes[] = 'An uploaded file could not be attached.';
                        $logNotes[] = 'upload_omitted_disallowed_disk';

                        continue;
                    }

                    if (! $this->isSafeRelativePath($path)) {
                        $notes[] = 'An uploaded file could not be attached.';
                        $logNotes[] = 'upload_omitted_invalid_path';

                        continue;
                    }

                    if ($scanEnabled && ! $this->isUploadVerifiedClean($disk, $path)) {
                        $notes[] = 'An uploaded file was omitted because its security scan is not clean.';
                        $logNotes[] = 'upload_omitted_scan_not_clean';

                        continue;
                    }

                    $filesystem = Storage::disk($disk);
                    if (! $filesystem->exists($path)) {
                        continue;
                    }

                    $size = $filesystem->size($path);
                    if ($totalBytes + $size > $maxTotalBytes) {
                        $notes[] = 'One or more uploaded files exceeded the email attachment limit; please view them online.';
                        $logNotes[] = 'attachments_exceeded_max_total_mb';

                        continue;
                    }

                    $attachment = MailAttachment::fromStorageDisk($disk, $path);
                    if (isset($ref['name']) && is_string($ref['name'])) {
                        $safeName = trim(str_replace(["\r", "\n", "\0", '/', '\\'], '', basename($ref['name'])));
                        if ($safeName !== '') {
                            $attachment->as($safeName);
                        }
                    }
                    if (isset($ref['mime']) && is_string($ref['mime']) && trim($ref['mime']) !== '') {
                        $attachment->withMime(trim($ref['mime']));
                    }

                    $attachments[] = $attachment;
                    $totalBytes += $size;
                }
            }
        }

        return [
            'attachments' => $attachments,
            'pdfFallbackNotice' => $pdfFallbackNotice,
            'notes' => $notes,
            'logNote' => $logNotes !== [] ? implode('; ', array_unique($logNotes)) : null,
        ];
    }

    /**
     * @param  list<MailAttachment>  $mailAttachments
     * @param  list<string>  $attachmentNotes
     */
    private function buildNotification(
        array $mailAttachments,
        ?string $pdfFallbackNotice,
        array $attachmentNotes,
    ): FormSubmissionNotification {
        $subject = is_string($this->rendered['subject'] ?? null) ? $this->rendered['subject'] : 'Form notification';
        $intro = is_string($this->rendered['intro'] ?? null) ? $this->rendered['intro'] : null;

        /** @var list<string> $lines */
        $lines = [];
        if (is_array($this->rendered['lines'] ?? null)) {
            foreach ($this->rendered['lines'] as $line) {
                if (is_string($line)) {
                    $lines[] = $line;
                }
            }
        }

        /** @var array<string, string> $summary */
        $summary = [];
        if (is_array($this->rendered['summary'] ?? null)) {
            foreach ($this->rendered['summary'] as $k => $v) {
                if (is_string($k) && is_string($v)) {
                    $summary[$k] = $v;
                }
            }
        }

        /** @var list<string> $cc */
        $cc = is_array($this->rendered['cc'] ?? null) ? array_values(array_filter($this->rendered['cc'], 'is_string')) : [];
        /** @var list<string> $bcc */
        $bcc = is_array($this->rendered['bcc'] ?? null) ? array_values(array_filter($this->rendered['bcc'], 'is_string')) : [];
        /** @var list<array<string, mixed>>|null $slackBlocks */
        $slackBlocks = is_array($this->rendered['slackBlocks'] ?? null) ? array_values($this->rendered['slackBlocks']) : null;
        /** @var array<string, mixed>|null $teamsCard */
        $teamsCard = is_array($this->rendered['teamsCard'] ?? null) ? $this->rendered['teamsCard'] : null;

        return new FormSubmissionNotification(
            ruleKey: $this->ruleKey,
            formKey: $this->formKey,
            submissionId: $this->submissionId,
            submissionReference: is_string($this->rendered['submissionReference'] ?? null) ? $this->rendered['submissionReference'] : null,
            trigger: $this->trigger,
            channel: $this->channel,
            category: $this->category,
            subject: $subject,
            intro: $intro,
            lines: $lines,
            summary: $summary,
            markdownView: is_string($this->rendered['markdownView'] ?? null) ? $this->rendered['markdownView'] : null,
            bladeView: is_string($this->rendered['bladeView'] ?? null) ? $this->rendered['bladeView'] : null,
            viewUrl: is_string($this->rendered['viewUrl'] ?? null) ? $this->rendered['viewUrl'] : null,
            editUrl: is_string($this->rendered['editUrl'] ?? null) ? $this->rendered['editUrl'] : null,
            inboxUrl: is_string($this->rendered['inboxUrl'] ?? null) ? $this->rendered['inboxUrl'] : null,
            unsubscribeUrl: is_string($this->rendered['unsubscribeUrl'] ?? null) ? $this->rendered['unsubscribeUrl'] : null,
            localeCode: is_string($this->rendered['locale'] ?? null) ? $this->rendered['locale'] : null,
            routeKey: is_string($this->recipientRef['routeKey'] ?? null) ? $this->recipientRef['routeKey'] : null,
            mailerName: is_string($this->rendered['mailer'] ?? null) ? $this->rendered['mailer'] : null,
            mailAttachments: $mailAttachments,
            slackBlocks: $slackBlocks,
            teamsCard: $teamsCard,
            pdfFallbackNotice: $pdfFallbackNotice,
            fromAddress: is_string($this->rendered['fromAddress'] ?? null) ? $this->rendered['fromAddress'] : null,
            fromName: is_string($this->rendered['fromName'] ?? null) ? $this->rendered['fromName'] : null,
            replyToAddress: is_string($this->rendered['replyToAddress'] ?? null) ? $this->rendered['replyToAddress'] : null,
            replyToName: is_string($this->rendered['replyToName'] ?? null) ? $this->rendered['replyToName'] : null,
            cc: $cc,
            bcc: $bcc,
            slackChannel: is_string($this->rendered['slackChannel'] ?? null) ? $this->rendered['slackChannel'] : null,
            attachmentNotes: $attachmentNotes,
            tenantId: $this->tenantId,
            notificationLogId: $this->logId,
            preEscaped: ($this->rendered['preEscaped'] ?? true) === true,
            unsubscribeOneClickUrl: is_string($this->rendered['unsubscribeOneClickUrl'] ?? null) ? $this->rendered['unsubscribeOneClickUrl'] : null,
        );
    }

    private function isDiskAllowed(ConfigRepository $config, string $disk): bool
    {
        if (preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $disk) !== 1) {
            return false;
        }

        $configuredDisks = $config->get('filesystems.disks', []);
        if (! is_array($configuredDisks) || ! array_key_exists($disk, $configuredDisks)) {
            return false;
        }

        $explicitAllowlist = $config->get('form-builder.notifications.mail.attachments.allowed_disks');
        if (is_array($explicitAllowlist) && $explicitAllowlist !== []) {
            $allowed = [];
            foreach ($explicitAllowlist as $entry) {
                if (is_string($entry) && trim($entry) !== '') {
                    $allowed[] = trim($entry);
                }
            }

            if ($allowed !== [] && ! in_array($disk, $allowed, true)) {
                return false;
            }
        }

        return true;
    }

    private function isSafeRelativePath(string $path): bool
    {
        if ($path === '' || str_starts_with($path, '/')) {
            return false;
        }

        if (str_contains($path, '\\') || preg_match('/[\x00-\x1F\x7F]/', $path) === 1) {
            return false;
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }

    private function isUploadVerifiedClean(string $disk, string $path): bool
    {
        if (! Schema::hasTable(TempUpload::configuredTable())) {
            return false;
        }

        $query = TempUpload::query()
            ->where('form_key', $this->formKey)
            ->where('disk', $disk)
            ->where('path', $path);

        if ($this->tenantId === null) {
            $query->whereNull('tenant_id');
        } else {
            $query->where('tenant_id', $this->tenantId);
        }

        $upload = $query->orderByDesc('created_at')->first();
        if (! $upload instanceof TempUpload) {
            return false;
        }

        if ($upload->scan_status !== 'clean') {
            return false;
        }

        if (in_array($upload->status, [
            TempUploadStatus::Deleted,
            TempUploadStatus::Expired,
            TempUploadStatus::Infected,
            TempUploadStatus::Quarantined,
            TempUploadStatus::Rejected,
            TempUploadStatus::ScanFailed,
        ], true)) {
            return false;
        }

        if (
            $upload->status !== TempUploadStatus::Promoted
            && $upload->expires_at->setTimezone('UTC')->lessThanOrEqualTo(CarbonImmutable::now('UTC'))
        ) {
            return false;
        }

        return true;
    }

    private function resolveForm(Container $container, FormSubmission $submission): AbstractForm
    {
        if ($submission->form_class !== null && $submission->form_class !== '' && class_exists($submission->form_class)) {
            return $submission->form();
        }

        /** @var FormBuilderRegistry $registry */
        $registry = $container->make(FormBuilderRegistry::class);

        return $registry->resolve($submission->form_key);
    }

    private function isRateLimited(Container $container, ConfigRepository $config): bool
    {
        $limit = $this->resolveRateLimitSpec($config);
        if ($limit === null) {
            return false;
        }

        $cache = $this->resolveCache($container);
        if ($cache === null) {
            return false;
        }

        $count = $cache->get($this->rateLimitCacheKey($limit['bucket']), 0);

        return (is_int($count) ? $count : (is_numeric($count) ? (int) $count : 0)) >= $limit['max'];
    }

    private function recordRateLimitHit(Container $container, ConfigRepository $config): void
    {
        $limit = $this->resolveRateLimitSpec($config);
        if ($limit === null) {
            return;
        }

        $cache = $this->resolveCache($container);
        if ($cache === null) {
            return;
        }

        $key = $this->rateLimitCacheKey($limit['bucket']);
        $ttlSeconds = max(60, $limit['minutes'] * 60);

        if (! $cache->add($key, 1, $ttlSeconds)) {
            $cache->increment($key);
        }
    }

    /**
     * @return array{bucket: string, max: int, minutes: int}|null
     */
    private function resolveRateLimitSpec(ConfigRepository $config): ?array
    {
        if ($this->channel !== 'mail') {
            return null;
        }

        if ($this->isAnswerRecipient) {
            $raw = $config->get('form-builder.notifications.answer_recipients.rate_limit_per_address', '3,60');
            $parsed = $this->parseRateLimit($raw, 3, 60);

            return ['bucket' => 'answer', 'max' => $parsed[0], 'minutes' => $parsed[1]];
        }

        if ($this->ruleKey === Receipt::RULE_KEY) {
            $raw = $config->get('form-builder.receipts.rate_limit_per_address', '5,60');
            $parsed = $this->parseRateLimit($raw, 5, 60);

            return ['bucket' => 'receipt', 'max' => $parsed[0], 'minutes' => $parsed[1]];
        }

        return null;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function parseRateLimit(mixed $raw, int $defaultMax, int $defaultMinutes): array
    {
        if (! is_string($raw) || ! str_contains($raw, ',')) {
            return [$defaultMax, $defaultMinutes];
        }

        [$maxRaw, $minutesRaw] = explode(',', $raw, 2);
        $max = is_numeric(trim($maxRaw)) ? max(0, (int) trim($maxRaw)) : $defaultMax;
        $minutes = is_numeric(trim($minutesRaw)) ? max(1, (int) trim($minutesRaw)) : $defaultMinutes;

        return [$max, $minutes];
    }

    private function rateLimitCacheKey(string $bucket): string
    {
        return 'fb:notif_addr:'.ScopeHash::make($this->tenantId, 'notifications', $bucket, $this->recipientHash);
    }

    private function resolveCache(Container $container): ?CacheRepository
    {
        if (! $container->bound('cache.store')) {
            return null;
        }

        return $container->make('cache.store');
    }

    private function extractRetryAfter(Throwable $exception): ?int
    {
        $reflection = new ReflectionObject($exception);

        if ($reflection->hasProperty('retryAfterSeconds')) {
            $property = $reflection->getProperty('retryAfterSeconds');
            if ($property->isPublic()) {
                $value = $property->getValue($exception);
                if (is_int($value) && $value > 0) {
                    return min(3600, $value);
                }
            }
        }

        if ($reflection->hasMethod('getRetryAfter')) {
            $method = $reflection->getMethod('getRetryAfter');
            if ($method->isPublic() && $method->getNumberOfRequiredParameters() === 0) {
                $value = $method->invoke($exception);
                if (is_int($value) && $value > 0) {
                    return min(3600, $value);
                }
            }
        }

        return null;
    }

    private function sanitizeError(Throwable $exception): string
    {
        $raw = $exception::class.': '.$exception->getMessage();
        // Redact URLs and email addresses so webhook secrets or PII never reach log rows.
        $scrubbed = preg_replace([
            '/https?:\/\/[^\s"\']+/i',
            '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/',
        ], [
            '[URL]',
            '[EMAIL]',
        ], $raw);

        $clean = is_string($scrubbed) ? $scrubbed : $exception::class;

        return mb_substr($clean, 0, 500, 'UTF-8');
    }
}
