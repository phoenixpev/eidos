<?php

declare(strict_types=1);

namespace Eidos\Forms\Notifications;

use Eidos\Forms\Exceptions\NotificationConfigurationException;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Notifications\Models\FormNotificationLog;

final class Receipt
{
    public const RULE_KEY = '__receipt';

    private string $subject = 'We received your submission ({{ $submission.reference }})';

    private ?string $intro = null;

    private bool $includeSummary = false;

    /** @var list<string>|null */
    private ?array $summaryOnly = null;

    /** @var list<string> */
    private array $summaryExcept = [];

    private bool $attachPdf = false;

    private ?string $pdfFilename = null;

    private bool $includeViewLink = false;

    private bool $includeEditLink = false;

    private bool $resendOnEdit = false;

    private bool $requireVerifiedEmail = false;

    /** @var list<string> */
    private array $revealFields = [];

    private ?string $queue = null;

    private function __construct() {}

    public static function make(): self
    {
        return new self;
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

    /**
     * @param  list<string>|null  $only
     * @param  list<string>  $except
     */
    public function includeSummary(?array $only = null, array $except = []): self
    {
        $this->includeSummary = true;
        $this->summaryOnly = $only !== null ? array_values($only) : null;
        $this->summaryExcept = array_values($except);

        return $this;
    }

    public function attachPdf(bool $attach = true, ?string $filename = null): self
    {
        $this->attachPdf = $attach;
        $this->pdfFilename = $filename !== null && trim($filename) !== '' ? trim($filename) : null;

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

    public function resendOnEdit(bool $resend = true): self
    {
        $this->resendOnEdit = $resend;

        return $this;
    }

    public function requireVerifiedEmail(bool $require = false): self
    {
        $this->requireVerifiedEmail = $require;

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

    public function queue(?string $queue): self
    {
        $trimmed = $queue !== null ? trim($queue) : null;
        $this->queue = $trimmed !== '' ? $trimmed : null;

        return $this;
    }

    public function hasPdfAttachment(): bool
    {
        return $this->attachPdf;
    }

    public function getPdfFilename(): ?string
    {
        return $this->pdfFilename;
    }

    public function resendsOnEdit(): bool
    {
        return $this->resendOnEdit;
    }

    public function requiresVerifiedEmail(): bool
    {
        return $this->requireVerifiedEmail;
    }

    /**
     * Compile this receipt into the reserved `__receipt` NotificationRule.
     *
     * @throws NotificationConfigurationException
     */
    public function toNotificationRule(?AbstractForm $form = null): NotificationRule
    {
        if ($form !== null && $form->getConfig()->getSubmissionConfig()?->enabled !== true) {
            throw new NotificationConfigurationException(
                'Receipt notifications require storeSubmissions() to be enabled on the form.',
                context: ['form_key' => $form->id()],
            );
        }

        $triggers = [NotificationTrigger::processed()];
        if ($this->resendOnEdit) {
            $triggers[] = NotificationTrigger::edited();
        }

        $rule = NotificationRule::make(self::RULE_KEY)
            ->label('Receipt')
            ->on(...$triggers)
            ->to(Recipient::submitter())
            ->via(['mail'])
            ->category(FormNotificationLog::CATEGORY_TRANSACTIONAL)
            ->subject($this->subject)
            ->includeViewLink($this->includeViewLink)
            ->includeEditLink($this->includeEditLink)
            ->requireVerifiedEmail($this->requireVerifiedEmail);

        if ($this->intro !== null) {
            $rule->intro($this->intro);
        }

        if ($this->includeSummary) {
            $rule->includeSummary($this->summaryOnly, $this->summaryExcept);
        }

        if ($this->attachPdf) {
            $rule->attach(Attachment::submissionPdf($this->pdfFilename));
        }

        if ($this->revealFields !== []) {
            $rule->revealFields($this->revealFields);
        }

        if ($this->queue !== null) {
            $rule->queue($this->queue);
        }

        return $rule;
    }
}
