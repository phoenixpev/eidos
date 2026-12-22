<?php

declare(strict_types=1);

namespace Eidos\Forms\Resume\Mail;

use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

/**
 * Magic-link resume email sent to guests who choose "Save and continue later".
 *
 * Intentionally excludes all form answer values; carries only the form label,
 * expiry timestamp, and the single-use selector/verifier resume URL.
 */
final class ResumeLinkMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public readonly string $sanitizedFormLabel;

    public function __construct(
        public readonly string $formLabel,
        public readonly string $resumeUrl,
        public readonly CarbonImmutable $expiresAt,
        public readonly ?string $clientTimezone = null,
        public readonly ?string $formKey = null,
    ) {
        $cleaned = trim(str_replace(["\r", "\n", "\0"], '', $formLabel));
        $this->sanitizedFormLabel = $cleaned !== '' ? $cleaned : 'Your form';
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "Continue your {$this->sanitizedFormLabel}",
        );
    }

    public function headers(): Headers
    {
        return new Headers(
            text: [
                'Auto-Submitted' => 'auto-generated',
                'X-Auto-Response-Suppress' => 'OOF, AutoReply',
            ],
        );
    }

    public function content(): Content
    {
        return new Content(
            htmlString: $this->renderHtml(),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'formLabel' => $this->sanitizedFormLabel,
            'formKey' => $this->formKey,
            'resumeUrl' => '[REDACTED]',
            'expiresAt' => $this->expiresAt->setTimezone('UTC')->toIso8601String(),
            'clientTimezone' => $this->clientTimezone,
        ];
    }

    private function renderHtml(): string
    {
        $label = $this->escape($this->sanitizedFormLabel);
        $url = $this->escape($this->resumeUrl);
        $displayTz = $this->clientTimezone !== null && $this->clientTimezone !== ''
            ? $this->clientTimezone
            : 'UTC';
        $expiryFormatted = $this->escape(
            $this->expiresAt->setTimezone($displayTz)->format('Y-m-d H:i T'),
        );

        return '<!DOCTYPE html>'
            .'<html lang="en">'
            .'<head><meta charset="UTF-8"><title>Continue your '.$label.'</title></head>'
            .'<body style="font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;color:#0f172a;margin:0;padding:24px;background:#f8fafc;">'
            .'<div style="max-width:560px;margin:0 auto;background:#ffffff;border:1px solid #e2e8f0;border-radius:8px;padding:24px;">'
            .'<h1 style="margin:0 0 12px;font-size:18px;color:#0f172a;">Continue your '.$label.'</h1>'
            .'<p style="margin:0 0 16px;font-size:14px;line-height:1.5;color:#334155;">'
            .'Use the button below to return to your saved progress. This link can only be used once and expires on <strong>'.$expiryFormatted.'</strong>.'
            .'</p>'
            .'<p style="margin:0 0 20px;">'
            .'<a href="'.$url.'" rel="noreferrer" style="display:inline-block;background:#0f172a;color:#ffffff;text-decoration:none;font-size:14px;font-weight:600;padding:10px 18px;border-radius:6px;">Resume form</a>'
            .'</p>'
            .'<p style="margin:0;font-size:12px;line-height:1.5;color:#64748b;">'
            .'If you did not request this link, you can safely ignore this email.'
            .'</p>'
            .'</div>'
            .'</body>'
            .'</html>';
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
