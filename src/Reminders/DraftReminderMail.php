<?php

declare(strict_types=1);

namespace Eidos\Forms\Reminders;

use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use SensitiveParameter;

/**
 * Abandon-reminder email containing zero form answer values.
 *
 * Includes RFC 8058 one-click unsubscribe headers when a signed one-click URL is provided.
 */
final class DraftReminderMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public readonly string $sanitizedFormLabel;

    public readonly string $sanitizedSubject;

    private readonly string $resumeUrl;

    private readonly ?string $unsubscribeUrl;

    private readonly ?string $oneClickUnsubscribeUrl;

    public function __construct(
        public readonly string $formLabel,
        #[SensitiveParameter] string $resumeUrl,
        public readonly ?CarbonImmutable $expiresAt = null,
        public readonly ?string $clientTimezone = null,
        public readonly ?string $formKey = null,
        ?string $subject = null,
        #[SensitiveParameter] ?string $unsubscribeUrl = null,
        #[SensitiveParameter] ?string $oneClickUnsubscribeUrl = null,
        public readonly ?string $viewName = null,
    ) {
        $cleanedLabel = trim(str_replace(["\r", "\n", "\0"], '', $formLabel));
        $this->sanitizedFormLabel = $cleanedLabel !== '' ? $cleanedLabel : 'Your form';

        $cleanedSubject = $subject !== null ? trim(str_replace(["\r", "\n", "\0"], '', $subject)) : '';
        $this->sanitizedSubject = $cleanedSubject !== ''
            ? $cleanedSubject
            : "You haven't finished your {$this->sanitizedFormLabel}";

        $this->resumeUrl = $resumeUrl;
        $this->unsubscribeUrl = $unsubscribeUrl;
        $this->oneClickUnsubscribeUrl = $oneClickUnsubscribeUrl;
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->sanitizedSubject,
        );
    }

    public function headers(): Headers
    {
        $headers = [
            'Auto-Submitted' => 'auto-generated',
            'X-Auto-Response-Suppress' => 'OOF, AutoReply',
        ];

        $listUnsubscribe = $this->oneClickUnsubscribeUrl ?? $this->unsubscribeUrl;
        if ($listUnsubscribe !== null && $listUnsubscribe !== '') {
            $sanitizedUrl = str_replace(["\r", "\n", "\0", '<', '>'], '', $listUnsubscribe);
            $headers['List-Unsubscribe'] = '<'.$sanitizedUrl.'>';
            if ($this->oneClickUnsubscribeUrl !== null && $this->oneClickUnsubscribeUrl !== '') {
                $headers['List-Unsubscribe-Post'] = 'List-Unsubscribe=One-Click';
            }
        }

        return new Headers(text: $headers);
    }

    public function content(): Content
    {
        if ($this->viewName !== null && $this->viewName !== '') {
            return new Content(
                view: $this->viewName,
                with: [
                    'formLabel' => $this->sanitizedFormLabel,
                    'formKey' => $this->formKey,
                    'resumeUrl' => $this->resumeUrl,
                    'expiresAt' => $this->expiresAt,
                    'clientTimezone' => $this->clientTimezone,
                    'unsubscribeUrl' => $this->unsubscribeUrl,
                ],
            );
        }

        return new Content(
            htmlString: $this->renderHtml(),
        );
    }

    public function resumeUrl(): string
    {
        return $this->resumeUrl;
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'formLabel' => $this->sanitizedFormLabel,
            'formKey' => $this->formKey,
            'subject' => $this->sanitizedSubject,
            'resumeUrl' => '[REDACTED]',
            'unsubscribeUrl' => $this->unsubscribeUrl !== null ? '[REDACTED]' : null,
            'oneClickUnsubscribeUrl' => $this->oneClickUnsubscribeUrl !== null ? '[REDACTED]' : null,
            'expiresAt' => $this->expiresAt?->setTimezone('UTC')->toIso8601String(),
            'clientTimezone' => $this->clientTimezone,
        ];
    }

    private function renderHtml(): string
    {
        $label = $this->escape($this->sanitizedFormLabel);
        $url = $this->escape($this->resumeUrl);

        $expiryParagraph = '';
        if ($this->expiresAt !== null) {
            $tz = $this->clientTimezone !== null && $this->clientTimezone !== '' ? $this->clientTimezone : 'UTC';
            $expiryFormatted = $this->escape($this->expiresAt->setTimezone($tz)->format('Y-m-d H:i T'));
            $expiryParagraph = ' Your saved draft expires on <strong>'.$expiryFormatted.'</strong>.';
        }

        $unsubHtml = '';
        if ($this->unsubscribeUrl !== null && $this->unsubscribeUrl !== '') {
            $unsubHtml = '<p style="margin:16px 0 0;font-size:12px;color:#64748b;">'
                .'Don\'t want reminders? <a href="'.$this->escape($this->unsubscribeUrl).'" rel="noreferrer" style="color:#475569;text-decoration:underline;">Unsubscribe</a>.'
                .'</p>';
        }

        return '<!DOCTYPE html>'
            .'<html lang="en">'
            .'<head><meta charset="UTF-8"><title>'.$this->escape($this->sanitizedSubject).'</title></head>'
            .'<body style="font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;color:#0f172a;margin:0;padding:24px;background:#f8fafc;">'
            .'<div style="max-width:560px;margin:0 auto;background:#ffffff;border:1px solid #e2e8f0;border-radius:8px;padding:24px;">'
            .'<h1 style="margin:0 0 12px;font-size:18px;color:#0f172a;">Finish your '.$label.'</h1>'
            .'<p style="margin:0 0 16px;font-size:14px;line-height:1.5;color:#334155;">'
            .'You have an unfinished draft waiting for you.'.$expiryParagraph
            .'</p>'
            .'<p style="margin:0 0 20px;">'
            .'<a href="'.$url.'" rel="noreferrer" style="display:inline-block;background:#0f172a;color:#ffffff;text-decoration:none;font-size:14px;font-weight:600;padding:10px 18px;border-radius:6px;">Continue form</a>'
            .'</p>'
            .$unsubHtml
            .'</div></body></html>';
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
