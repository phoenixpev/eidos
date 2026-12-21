<?php

declare(strict_types=1);

namespace Eidos\Forms\Mail;

use Eidos\Forms\Drivers\Destination\DestinationPayload;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use JsonException;

final class FormSubmissionSummaryMail extends Mailable
{
    public readonly string $formId;

    public readonly string $subjectLine;

    public function __construct(
        public readonly DestinationPayload $payload,
        ?string $subjectLine = null,
        ?string $formId = null,
    ) {
        $resolvedFormId = $formId ?? $payload->formId;
        $rawSubject = $subjectLine ?? "New submission: {$resolvedFormId}";

        $this->formId = $resolvedFormId;
        $this->subjectLine = trim(str_replace(["\r", "\n", "\0"], '', $rawSubject));
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->subjectLine !== '' ? $this->subjectLine : 'New form submission',
        );
    }

    public function content(): Content
    {
        return new Content(
            htmlString: $this->renderHtml(),
        );
    }

    private function renderHtml(): string
    {
        $title = $this->escape($this->subjectLine !== '' ? $this->subjectLine : "New submission: {$this->formId}");
        $formIdEscaped = $this->escape($this->formId);
        $actionRow = '';

        if ($this->payload->actionName !== null && $this->payload->actionName !== '') {
            $actionRow = '<p style="margin:0 0 12px;color:#475569;font-size:13px;">Action: <strong>'.$this->escape($this->payload->actionName).'</strong></p>';
        }

        $rows = '';
        foreach ($this->payload->data as $key => $value) {
            $escapedKey = $this->escape($key);
            $escapedValue = $this->escape($this->formatValue($value));
            $rows .= '<tr>'
                .'<th scope="row" style="text-align:left;padding:8px 12px;border-bottom:1px solid #e2e8f0;color:#334155;font-weight:600;vertical-align:top;">'.$escapedKey.'</th>'
                .'<td style="padding:8px 12px;border-bottom:1px solid #e2e8f0;color:#0f172a;vertical-align:top;white-space:pre-wrap;">'.$escapedValue.'</td>'
                .'</tr>';
        }

        if ($rows === '') {
            $rows = '<tr><td colspan="2" style="padding:12px;color:#64748b;">No fields submitted.</td></tr>';
        }

        return '<!DOCTYPE html>'
            .'<html lang="en">'
            .'<head><meta charset="UTF-8"><title>'.$title.'</title></head>'
            .'<body style="font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;color:#0f172a;margin:0;padding:24px;background:#f8fafc;">'
            .'<div style="max-width:640px;margin:0 auto;background:#ffffff;border:1px solid #e2e8f0;border-radius:8px;padding:24px;">'
            .'<h1 style="margin:0 0 8px;font-size:18px;color:#0f172a;">'.$title.'</h1>'
            .'<p style="margin:0 0 12px;color:#475569;font-size:13px;">Form: <strong>'.$formIdEscaped.'</strong></p>'
            .$actionRow
            .'<table style="width:100%;border-collapse:collapse;font-size:14px;">'
            .'<tbody>'.$rows.'</tbody>'
            .'</table>'
            .'</div>'
            .'</body>'
            .'</html>';
    }

    private function formatValue(mixed $value): string
    {
        if ($value === null) {
            return '—';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_string($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException) {
            return '[unserializable]';
        }
    }

    private function escape(string|int $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
