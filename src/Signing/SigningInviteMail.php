<?php

declare(strict_types=1);

namespace Eidos\Forms\Signing;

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
 * Signing invitation or reminder email.
 *
 * Intentionally carries zero form answer values or decline reasons.
 */
final class SigningInviteMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public readonly string $sanitizedEnvelopeLabel;

    public readonly string $sanitizedSignerRole;

    private readonly string $signingUrl;

    public function __construct(
        public readonly string $envelopeLabel,
        public readonly string $signerRole,
        #[SensitiveParameter] string $signingUrl,
        public readonly CarbonImmutable $expiresAt,
        public readonly bool $isReminder = false,
    ) {
        $cleanedLabel = trim(str_replace(["\r", "\n", "\0"], '', $envelopeLabel));
        $this->sanitizedEnvelopeLabel = $cleanedLabel !== '' ? $cleanedLabel : 'Document';

        $cleanedRole = trim(str_replace(["\r", "\n", "\0"], '', $signerRole));
        $this->sanitizedSignerRole = $cleanedRole !== '' ? $cleanedRole : 'Signer';

        $this->signingUrl = $signingUrl;
    }

    public function envelope(): Envelope
    {
        $prefix = $this->isReminder ? 'Reminder: signature requested for ' : 'Signature requested: ';

        return new Envelope(
            subject: $prefix.$this->sanitizedEnvelopeLabel,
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

    public function signingUrl(): string
    {
        return $this->signingUrl;
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'envelopeLabel' => $this->sanitizedEnvelopeLabel,
            'signerRole' => $this->sanitizedSignerRole,
            'signingUrl' => '[REDACTED]',
            'expiresAt' => $this->expiresAt->setTimezone('UTC')->toIso8601String(),
            'isReminder' => $this->isReminder,
        ];
    }

    private function renderHtml(): string
    {
        $label = $this->escape($this->sanitizedEnvelopeLabel);
        $url = $this->escape($this->signingUrl);
        $expiry = $this->escape($this->expiresAt->setTimezone('UTC')->format('Y-m-d H:i T'));
        $heading = $this->isReminder ? 'Reminder: please sign '.$label : 'Please sign '.$label;

        return '<!DOCTYPE html>'
            .'<html lang="en">'
            .'<head><meta charset="UTF-8"><title>'.$heading.'</title></head>'
            .'<body style="font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;color:#0f172a;margin:0;padding:24px;background:#f8fafc;">'
            .'<div style="max-width:560px;margin:0 auto;background:#ffffff;border:1px solid #e2e8f0;border-radius:8px;padding:24px;">'
            .'<h1 style="margin:0 0 12px;font-size:18px;color:#0f172a;">'.$heading.'</h1>'
            .'<p style="margin:0 0 16px;font-size:14px;line-height:1.5;color:#334155;">'
            .'Use the secure button below to review and sign the document. This signing link expires on <strong>'.$expiry.'</strong>.'
            .'</p>'
            .'<p style="margin:0 0 20px;">'
            .'<a href="'.$url.'" rel="noreferrer" style="display:inline-block;background:#0f172a;color:#ffffff;text-decoration:none;font-size:14px;font-weight:600;padding:10px 18px;border-radius:6px;">Review &amp; sign</a>'
            .'</p>'
            .'<p style="margin:0;font-size:12px;line-height:1.5;color:#64748b;">'
            .'If you did not expect this request, you can safely ignore this message.'
            .'</p>'
            .'</div></body></html>';
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
