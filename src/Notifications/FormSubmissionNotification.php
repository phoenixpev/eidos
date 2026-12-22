<?php

declare(strict_types=1);

namespace Eidos\Forms\Notifications;

use Eidos\Forms\Notifications\Models\FormNotificationLog;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Http\Request;
use Illuminate\Mail\Attachment as MailAttachment;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Routing\UrlGenerator;
use Symfony\Component\Mime\Email;

/**
 * Rendered notification dispatched through Laravel's notification channels (`mail`, `database`,
 * `slack`, `slack_webhook`, `teams`, or custom host channels).
 *
 * Carries only pre-rendered, redacted, sink-escaped values so transient submissions work safely
 * and no raw Eloquent models or unredacted PII leak into channel payloads.
 */
final class FormSubmissionNotification extends Notification
{
    /**
     * @param  list<string>  $lines
     * @param  array<string, string>  $summary
     * @param  list<MailAttachment>  $mailAttachments
     * @param  list<array<string, mixed>>|null  $slackBlocks
     * @param  array<string, mixed>|null  $teamsCard
     * @param  list<string>  $cc
     * @param  list<string>  $bcc
     * @param  list<string>  $attachmentNotes
     */
    public function __construct(
        public readonly string $ruleKey,
        public readonly string $formKey,
        public readonly ?string $submissionId,
        public readonly ?string $submissionReference,
        public readonly string $trigger,
        public readonly string $channel,
        public readonly string $category,
        public readonly string $subject,
        public readonly ?string $intro = null,
        public readonly array $lines = [],
        public readonly array $summary = [],
        public readonly ?string $markdownView = null,
        public readonly ?string $bladeView = null,
        public readonly ?string $viewUrl = null,
        public readonly ?string $editUrl = null,
        public readonly ?string $inboxUrl = null,
        public readonly ?string $unsubscribeUrl = null,
        public readonly ?string $localeCode = null,
        public readonly ?string $routeKey = null,
        public readonly ?string $mailerName = null,
        public readonly array $mailAttachments = [],
        public readonly ?array $slackBlocks = null,
        public readonly ?array $teamsCard = null,
        public readonly ?string $pdfFallbackNotice = null,
        public readonly ?string $fromAddress = null,
        public readonly ?string $fromName = null,
        public readonly ?string $replyToAddress = null,
        public readonly ?string $replyToName = null,
        public readonly array $cc = [],
        public readonly array $bcc = [],
        public readonly ?string $slackChannel = null,
        public readonly array $attachmentNotes = [],
        public readonly ?string $tenantId = null,
        public readonly ?string $notificationLogId = null,
        public readonly bool $preEscaped = true,
        public readonly ?string $unsubscribeOneClickUrl = null,
    ) {
        if ($this->localeCode !== null && $this->localeCode !== '') {
            $this->locale($this->localeCode);
        }
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return [$this->channel];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $cleanSubject = AnswerPipingRenderer::sanitizeSingleLine($this->subject);
        $message = (new MailMessage)->subject($cleanSubject !== '' ? $cleanSubject : 'Form notification');

        if ($this->mailerName !== null && $this->mailerName !== '') {
            $message->mailer($this->mailerName);
        }

        if ($this->fromAddress !== null && $this->fromAddress !== '') {
            $cleanFrom = AnswerPipingRenderer::sanitizeSingleLine($this->fromAddress);
            $cleanFromName = $this->fromName !== null ? AnswerPipingRenderer::sanitizeSingleLine($this->fromName) : null;
            $message->from($cleanFrom, $cleanFromName !== '' ? $cleanFromName : null);
        }

        if ($this->replyToAddress !== null && $this->replyToAddress !== '') {
            $cleanReply = AnswerPipingRenderer::sanitizeSingleLine($this->replyToAddress);
            $cleanReplyName = $this->replyToName !== null ? AnswerPipingRenderer::sanitizeSingleLine($this->replyToName) : null;
            $message->replyTo($cleanReply, $cleanReplyName !== '' ? $cleanReplyName : null);
        }

        foreach ($this->cc as $ccAddress) {
            $clean = AnswerPipingRenderer::sanitizeSingleLine($ccAddress);
            if ($clean !== '') {
                $message->cc($clean);
            }
        }

        foreach ($this->bcc as $bccAddress) {
            $clean = AnswerPipingRenderer::sanitizeSingleLine($bccAddress);
            if ($clean !== '') {
                $message->bcc($clean);
            }
        }

        $explicitOneClick = $this->unsubscribeOneClickUrl !== null && $this->unsubscribeOneClickUrl !== ''
            ? $this->unsubscribeOneClickUrl
            : null;
        $oneClickUrl = $this->category === FormNotificationLog::CATEGORY_REMINDER
            ? ($explicitOneClick ?? $this->deriveOneClickUnsubscribeUrl($this->unsubscribeUrl) ?? $this->unsubscribeUrl)
            : $explicitOneClick;

        $viewData = [
            'ruleKey' => $this->ruleKey,
            'formKey' => $this->formKey,
            'submissionId' => $this->submissionId,
            'reference' => $this->submissionReference,
            'trigger' => $this->trigger,
            'subject' => $cleanSubject,
            'intro' => $this->intro,
            'lines' => $this->lines,
            'summary' => $this->summary,
            'viewUrl' => $this->viewUrl,
            'editUrl' => $this->editUrl,
            'inboxUrl' => $this->inboxUrl,
            'pdfFallbackNotice' => $this->pdfFallbackNotice,
            'attachmentNotes' => $this->attachmentNotes,
            'unsubscribeUrl' => $this->unsubscribeUrl,
            'unsubscribeOneClickUrl' => $oneClickUrl,
        ];

        $container = IlluminateContainer::getInstance();
        $viewFactory = $container->bound('view') ? $container->make('view') : null;
        if (! $viewFactory instanceof ViewFactory) {
            $viewFactory = null;
        }

        if ($this->markdownView !== null && $viewFactory !== null && $viewFactory->exists($this->markdownView)) {
            $message->markdown($this->markdownView, $viewData);
        } elseif ($this->bladeView !== null && $viewFactory !== null && $viewFactory->exists($this->bladeView)) {
            $message->view($this->bladeView, $viewData);
        } else {
            if ($this->intro !== null && $this->intro !== '') {
                $message->line($this->intro);
            }

            foreach ($this->lines as $line) {
                $message->line($line);
            }

            foreach ($this->summary as $label => $value) {
                $message->line("{$label}: {$value}");
            }

            if ($this->pdfFallbackNotice !== null && $this->pdfFallbackNotice !== '') {
                $message->line($this->pdfFallbackNotice);
            }

            foreach ($this->attachmentNotes as $note) {
                $message->line($note);
            }

            $actionUrl = $this->viewUrl ?? $this->editUrl ?? $this->inboxUrl;
            if ($actionUrl !== null && $actionUrl !== '') {
                $actionLabel = $this->viewUrl !== null
                    ? 'View submission'
                    : ($this->editUrl !== null ? 'Edit submission' : 'View in inbox');
                $message->action($actionLabel, $actionUrl);
            }

            if ($this->editUrl !== null && $this->viewUrl !== null && $this->editUrl !== $this->viewUrl) {
                $message->line('Edit submission: '.$this->editUrl);
            }
        }

        foreach ($this->mailAttachments as $attachment) {
            $message->attach($attachment);
        }

        if ($oneClickUrl !== null && $oneClickUrl !== '' && $this->category === FormNotificationLog::CATEGORY_REMINDER) {
            $unsubUrl = AnswerPipingRenderer::sanitizeSingleLine($oneClickUrl);
            if ($unsubUrl !== '') {
                $message->withSymfonyMessage(static function (Email $email) use ($unsubUrl): void {
                    $headers = $email->getHeaders();
                    $headers->addTextHeader('List-Unsubscribe', "<{$unsubUrl}>");
                    $headers->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
                });
            }
        }

        return $message;
    }

    private function deriveOneClickUnsubscribeUrl(?string $showUrl): ?string
    {
        if ($showUrl === null || $showUrl === '') {
            return null;
        }

        $container = IlluminateContainer::getInstance();
        if (! $container->bound('router') || ! $container->bound('url')) {
            return null;
        }

        $router = $container->make('router');
        if (
            ! $router->has('form-builder.notifications.unsubscribe.show')
            || ! $router->has('form-builder.notifications.unsubscribe.one-click')
        ) {
            return null;
        }

        $urlGenerator = $container->make('url');
        if (! $urlGenerator instanceof UrlGenerator) {
            return null;
        }

        $parsed = parse_url($showUrl);
        if (! is_array($parsed) || ! isset($parsed['path'], $parsed['query'])) {
            return null;
        }

        $expectedPath = parse_url($urlGenerator->route('form-builder.notifications.unsubscribe.show'), PHP_URL_PATH);
        if (! is_string($expectedPath) || rtrim($parsed['path'], '/') !== rtrim($expectedPath, '/')) {
            return null;
        }

        if (! $urlGenerator->hasValidSignature(Request::create($showUrl))) {
            return null;
        }

        $query = [];
        parse_str($parsed['query'], $query);
        $emailHash = $query['email_hash'] ?? null;
        $scope = $query['scope'] ?? null;
        if (! is_string($emailHash) || preg_match('/\A[a-f0-9]{64}\z/', $emailHash) !== 1) {
            return null;
        }
        if (! is_string($scope) || $scope === '') {
            return null;
        }

        $params = [
            'email_hash' => $emailHash,
            'scope' => $scope,
        ];

        $tenantId = $query['tenant_id'] ?? null;
        if (is_string($tenantId) && $tenantId !== '') {
            $params['tenant_id'] = $tenantId;
        }

        return $urlGenerator->signedRoute('form-builder.notifications.unsubscribe.one-click', $params);
    }

    /**
     * @return array{
     *     rule_key: string,
     *     form_key: string,
     *     submission_id: string|null,
     *     reference: string|null,
     *     trigger: string,
     *     category: string,
     *     subject: string,
     *     intro: string|null,
     *     lines: list<string>,
     *     summary: array<string, string>,
     *     view_url: string|null,
     *     edit_url: string|null,
     *     inbox_url: string|null,
     * }
     */
    public function toArray(object $notifiable): array
    {
        return [
            'rule_key' => $this->ruleKey,
            'form_key' => $this->formKey,
            'submission_id' => $this->submissionId,
            'reference' => $this->submissionReference,
            'trigger' => $this->trigger,
            'category' => $this->category,
            'subject' => $this->subject,
            'intro' => $this->intro,
            'lines' => $this->lines,
            'summary' => $this->summary,
            'view_url' => $this->viewUrl,
            'edit_url' => $this->editUrl,
            'inbox_url' => $this->inboxUrl,
        ];
    }

    /**
     * Structured payload consumed by `SlackWebhookChannel` (E03 Block Kit builder + SSRF guard).
     *
     * @return array{
     *     channel: 'slack_webhook',
     *     ruleKey: string,
     *     formKey: string,
     *     submissionId: string|null,
     *     submissionReference: string|null,
     *     trigger: string,
     *     subject: string,
     *     intro: string|null,
     *     lines: list<string>,
     *     summary: array<string, string>,
     *     blocks: list<array<string, mixed>>|null,
     *     inboxUrl: string|null,
     *     viewUrl: string|null,
     *     routeKey: string|null,
     *     tenantId: string|null,
     *     notificationLogId: string|null,
     *     preEscaped: bool,
     * }
     */
    public function toSlackWebhook(object $notifiable): array
    {
        return [
            'channel' => 'slack_webhook',
            'ruleKey' => $this->ruleKey,
            'formKey' => $this->formKey,
            'submissionId' => $this->submissionId,
            'submissionReference' => $this->submissionReference,
            'trigger' => $this->trigger,
            'subject' => $this->subject,
            'intro' => $this->intro,
            'lines' => $this->lines,
            'summary' => $this->summary,
            'blocks' => $this->slackBlocks,
            'inboxUrl' => $this->inboxUrl,
            'viewUrl' => $this->viewUrl,
            'routeKey' => $this->routeKey,
            'tenantId' => $this->tenantId,
            'notificationLogId' => $this->notificationLogId,
            'preEscaped' => $this->preEscaped,
        ];
    }

    /**
     * Structured payload consumed by `TeamsWebhookChannel` (E03 Adaptive Card v1.4 builder + SSRF guard).
     *
     * @return array{
     *     channel: 'teams',
     *     ruleKey: string,
     *     formKey: string,
     *     submissionId: string|null,
     *     submissionReference: string|null,
     *     trigger: string,
     *     subject: string,
     *     intro: string|null,
     *     lines: list<string>,
     *     summary: array<string, string>,
     *     card: array<string, mixed>|null,
     *     inboxUrl: string|null,
     *     viewUrl: string|null,
     *     routeKey: string|null,
     *     tenantId: string|null,
     *     notificationLogId: string|null,
     *     preEscaped: bool,
     * }
     */
    public function toTeams(object $notifiable): array
    {
        return [
            'channel' => 'teams',
            'ruleKey' => $this->ruleKey,
            'formKey' => $this->formKey,
            'submissionId' => $this->submissionId,
            'submissionReference' => $this->submissionReference,
            'trigger' => $this->trigger,
            'subject' => $this->subject,
            'intro' => $this->intro,
            'lines' => $this->lines,
            'summary' => $this->summary,
            'card' => $this->teamsCard,
            'inboxUrl' => $this->inboxUrl,
            'viewUrl' => $this->viewUrl,
            'routeKey' => $this->routeKey,
            'tenantId' => $this->tenantId,
            'notificationLogId' => $this->notificationLogId,
            'preEscaped' => $this->preEscaped,
        ];
    }

    /**
     * Generic outbound chat payload helper for `OutboundChatChannelContract::sendPayload()`.
     *
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return $this->channel === 'teams'
            ? $this->toTeams($this)
            : $this->toSlackWebhook($this);
    }
}
