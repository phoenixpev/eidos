<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Certificate of Completion &mdash; {{ $envelopeLabel }}</title>
    <style>
        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            font-size: 10pt;
            line-height: 1.45;
            color: #0f172a;
            margin: 0;
            padding: 20pt;
        }
        h1 {
            font-size: 18pt;
            margin: 0 0 4pt 0;
            color: #0f172a;
        }
        h2 {
            font-size: 12pt;
            margin: 18pt 0 6pt 0;
            padding-bottom: 3pt;
            border-bottom: 1px solid #cbd5e1;
            color: #1e293b;
        }
        .meta {
            width: 100%;
            border-collapse: collapse;
            margin-top: 8pt;
        }
        .meta th,
        .meta td {
            text-align: left;
            padding: 4pt 6pt;
            border-bottom: 1px solid #e2e8f0;
            vertical-align: top;
        }
        .meta th {
            width: 28%;
            color: #475569;
            font-weight: 600;
        }
        .signer-card {
            border: 1px solid #cbd5e1;
            border-radius: 4pt;
            padding: 8pt 10pt;
            margin-bottom: 8pt;
            page-break-inside: avoid;
            break-inside: avoid;
        }
        .events {
            width: 100%;
            border-collapse: collapse;
            font-size: 8.5pt;
        }
        .events th,
        .events td {
            text-align: left;
            padding: 4pt;
            border-bottom: 1px solid #e2e8f0;
            vertical-align: top;
        }
        .mono {
            font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
            font-size: 7.5pt;
            word-break: break-all;
        }
        .badge-valid {
            display: inline-block;
            padding: 2pt 6pt;
            background: #dcfce7;
            color: #166534;
            border-radius: 3pt;
            font-weight: 600;
            font-size: 9pt;
        }
        .badge-invalid {
            display: inline-block;
            padding: 2pt 6pt;
            background: #fee2e2;
            color: #991b1b;
            border-radius: 3pt;
            font-weight: 600;
            font-size: 9pt;
        }
        .disclaimer {
            margin-top: 18pt;
            padding-top: 8pt;
            border-top: 1px solid #cbd5e1;
            font-size: 8pt;
            color: #64748b;
        }
    </style>
</head>
<body>
    <h1>Certificate of Completion</h1>
    <p style="margin: 0 0 12pt 0; color: #475569;">{{ $envelopeLabel }}</p>

    <table class="meta">
        <tr>
            <th>Envelope ID</th>
            <td class="mono">{{ $envelopeId }}</td>
        </tr>
        <tr>
            <th>Envelope Key</th>
            <td>{{ $envelopeKey }}</td>
        </tr>
        <tr>
            <th>Submission Reference</th>
            <td>{{ $submissionReference }}</td>
        </tr>
        <tr>
            <th>Completed At (UTC)</th>
            <td>{{ $completedAtUtc }}</td>
        </tr>
        <tr>
            <th>Completed At (Local)</th>
            <td>{{ $completedAtLocal }}</td>
        </tr>
        <tr>
            <th>Frozen Content Hash (SHA-256)</th>
            <td class="mono">{{ $contentHash }}</td>
        </tr>
        @if (!empty($finalDocumentSha256))
            <tr>
                <th>Document Digest (SHA-256)</th>
                <td class="mono">{{ $finalDocumentSha256 }}</td>
            </tr>
        @endif
        <tr>
            <th>Audit Chain Integrity</th>
            <td>
                @if ($chainValid)
                    <span class="badge-valid">Verified ({{ $chainEventCount }} events)</span>
                @else
                    <span class="badge-invalid">Verification Failed</span>
                @endif
            </td>
        </tr>
    </table>

    <h2>Signers</h2>
    @foreach ($signers as $signer)
        <div class="signer-card">
            <div style="font-weight: 600; margin-bottom: 4pt;">
                {{ $signer['name'] ?? '[REDACTED]' }} &mdash; {{ $signer['role'] }} ({{ strtoupper($signer['status']) }})
            </div>
            <table class="meta" style="margin-top: 0;">
                <tr>
                    <th>Recipient</th>
                    <td>{{ $signer['maskedEmail'] }}</td>
                </tr>
                @if (!empty($signer['viewedAtUtc']))
                    <tr>
                        <th>Viewed</th>
                        <td>{{ $signer['viewedAtUtc'] }} ({{ $signer['viewedAtLocal'] }})</td>
                    </tr>
                @endif
                @if (!empty($signer['signedAtUtc']))
                    <tr>
                        <th>Signed</th>
                        <td>{{ $signer['signedAtUtc'] }} ({{ $signer['signedAtLocal'] }})</td>
                    </tr>
                @endif
                @if ($recordIpMode !== 'none' && !empty($signer['ip']))
                    <tr>
                        <th>{{ $recordIpMode === 'hash' ? 'IP Digest (HMAC-SHA256)' : 'IP Address' }}</th>
                        <td class="mono">{{ $signer['ip'] }}</td>
                    </tr>
                @endif
                @if (!empty($signer['userAgent']))
                    <tr>
                        <th>User Agent</th>
                        <td>{{ $signer['userAgent'] }}</td>
                    </tr>
                @endif
                @if (!empty($signer['consentText']))
                    <tr>
                        <th>Consent Snapshot</th>
                        <td>{{ $signer['consentText'] }}</td>
                    </tr>
                @endif
            </table>
        </div>
    @endforeach

    <h2>Append-Only Audit Trail</h2>
    <table class="events">
        <thead>
            <tr>
                <th>#</th>
                <th>Event</th>
                <th>Actor</th>
                <th>Timestamp (UTC)</th>
                <th>Event Hash (HMAC-SHA256)</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($events as $event)
                <tr>
                    <td>{{ $event['id'] }}</td>
                    <td>{{ $event['type'] }}</td>
                    <td>{{ $event['actorLabel'] }}</td>
                    <td>{{ $event['createdAtUtc'] }}</td>
                    <td class="mono">{{ $event['hash'] }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <p class="disclaimer">
        This certificate records simple electronic signature events backed by an HKDF-HMAC-SHA256 hash-chained audit trail.
        Legal suitability for qualified or advanced electronic signature requirements is the responsibility of the issuing application.
    </p>
</body>
</html>
