<!DOCTYPE html>
<html lang="{{ $locale }}" dir="{{ $dir }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $title }}</title>
    <style>
        @page {
            size: {{ $paper }};
            margin: 15mm;
        }

        * {
            box-sizing: border-box;
        }

        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            font-size: 11pt;
            line-height: 1.5;
            color: #111827;
            margin: 0;
            padding: 0;
            background: #ffffff;
        }

        .fb-print-header {
            border-bottom: 2px solid #111827;
            padding-bottom: 10pt;
            margin-bottom: 16pt;
        }

        .fb-print-logo {
            display: block;
            width: auto;
            margin-bottom: 8pt;
        }

        h1 {
            font-size: 18pt;
            margin: 0 0 4pt 0;
            line-height: 1.25;
        }

        h2 {
            font-size: 14pt;
            margin: 18pt 0 6pt 0;
            padding-bottom: 3pt;
            border-bottom: 1px solid #9ca3af;
        }

        .fb-print-section-desc,
        .fb-print-hint,
        .fb-print-note {
            font-size: 9.5pt;
            color: #374151;
            margin: 2pt 0 6pt 0;
        }

        .fb-print-note {
            font-style: italic;
        }

        .fb-print-list {
            list-style: none;
            padding: 0;
            margin: 0;
        }

        .fb-print-question {
            margin: 0 0 14pt 0;
            padding: 0;
            page-break-inside: avoid;
            break-inside: avoid;
        }

        .fb-print-label {
            display: block;
            font-weight: 600;
            margin: 0 0 3pt 0;
        }

        .fb-print-fieldset {
            border: 0;
            padding: 0;
            margin: 0;
        }

        .fb-print-number {
            margin-inline-end: 6pt;
        }

        .fb-print-line {
            border: 1px solid #374151;
            height: 24pt;
            width: 100%;
            margin-top: 3pt;
            display: flex;
            align-items: center;
            padding: 0 6pt;
        }

        .fb-print-textarea {
            border: 1px solid #374151;
            width: 100%;
            margin-top: 3pt;
        }

        .fb-print-textarea-row {
            border-bottom: 1px dotted #9ca3af;
            height: 22pt;
        }

        .fb-print-textarea-row:last-child {
            border-bottom: none;
        }

        .fb-print-comb {
            display: inline-table;
            border-collapse: collapse;
            margin-top: 3pt;
        }

        .fb-print-comb-cell {
            display: table-cell;
            width: 18pt;
            height: 24pt;
            border: 1px solid #374151;
            text-align: center;
            vertical-align: middle;
        }

        .fb-print-comb-sep {
            display: table-cell;
            width: 10pt;
            text-align: center;
            vertical-align: middle;
        }

        .fb-print-options {
            list-style: none;
            padding: 0;
            margin: 4pt 0 0 0;
        }

        .fb-print-option {
            margin: 3pt 0;
            display: table;
        }

        .fb-print-marker-cell {
            display: table-cell;
            width: 18pt;
            vertical-align: middle;
        }

        .fb-print-radio {
            display: inline-block;
            width: 11pt;
            height: 11pt;
            border: 1.2pt solid #111827;
            border-radius: 50%;
        }

        .fb-print-checkbox {
            display: inline-block;
            width: 11pt;
            height: 11pt;
            border: 1.2pt solid #111827;
        }

        .fb-print-option-label {
            display: table-cell;
            vertical-align: middle;
        }

        .fb-print-repeater-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 6pt;
        }

        .fb-print-repeater-table caption {
            text-align: start;
            font-weight: 600;
            margin-bottom: 3pt;
        }

        .fb-print-repeater-table th,
        .fb-print-repeater-table td {
            border: 1px solid #374151;
            padding: 5pt 6pt;
            text-align: start;
            vertical-align: top;
        }

        .fb-print-repeater-table td {
            height: 24pt;
        }

        .fb-print-signature {
            margin-top: 6pt;
            width: 100%;
            border-collapse: collapse;
        }

        .fb-print-signature td {
            padding-top: 22pt;
            border-bottom: 1px solid #111827;
            font-size: 9pt;
            color: #374151;
        }

        .fb-print-affix {
            font-size: 10pt;
            color: #374151;
            margin-inline: 4pt;
        }

        .fb-print-office-use {
            border: 1px dashed #6b7280;
            padding: 6pt 8pt;
            font-size: 9.5pt;
            color: #374151;
        }
    </style>
</head>
<body>
    <header class="fb-print-header">
        @if (is_array($branding) && isset($branding['logo']['url'], $branding['logo']['alt'], $branding['logo']['height']))
            <img
                class="fb-print-logo"
                src="{{ $branding['logo']['url'] }}"
                alt="{{ $branding['logo']['alt'] }}"
                height="{{ $branding['logo']['height'] }}"
            >
        @endif
        <h1>{{ $title }}</h1>
    </header>

    <main>
        @foreach ($sections as $section)
            <section>
                @if (!empty($section['heading']))
                    <h2>
                        @if (!empty($section['number']))
                            <span class="fb-print-number">{{ $section['number'] }}.</span>
                        @endif
                        {{ $section['heading'] }}
                    </h2>
                @endif

                @if (!empty($section['description']))
                    <p class="fb-print-section-desc">{{ $section['description'] }}</p>
                @endif

                @foreach ($section['notes'] ?? [] as $sectionNote)
                    <p class="fb-print-note">{{ $sectionNote }}</p>
                @endforeach

                <ol class="fb-print-list">
                    @foreach ($section['items'] ?? [] as $item)
                        <li class="fb-print-question">
                            @switch ($item['kind'])
                                @case ('calculated')
                                    <p class="fb-print-label">
                                        @if (!empty($item['number']))
                                            <span class="fb-print-number">{{ $item['number'] }}</span>
                                        @endif
                                        {{ $item['label'] }}
                                    </p>
                                    @if (!empty($item['hint']))
                                        <p class="fb-print-hint">{{ $item['hint'] }}</p>
                                    @endif
                                    @if (!empty($item['note']))
                                        <p class="fb-print-note">{{ $item['note'] }}</p>
                                    @endif
                                    <div id="blank-{{ $item['path'] }}" class="fb-print-office-use">Office use: calculated</div>
                                    @break

                                @case ('file')
                                    <p class="fb-print-label">
                                        @if (!empty($item['number']))
                                            <span class="fb-print-number">{{ $item['number'] }}</span>
                                        @endif
                                        {{ $item['label'] }}
                                    </p>
                                    @if (!empty($item['hint']))
                                        <p class="fb-print-hint">{{ $item['hint'] }}</p>
                                    @endif
                                    @if (!empty($item['note']))
                                        <p class="fb-print-note">{{ $item['note'] }}</p>
                                    @endif
                                    <div id="blank-{{ $item['path'] }}" class="fb-print-office-use">Attach: {{ $item['label'] }}</div>
                                    @break

                                @case ('signature')
                                    <p class="fb-print-label">
                                        @if (!empty($item['number']))
                                            <span class="fb-print-number">{{ $item['number'] }}</span>
                                        @endif
                                        {{ $item['label'] }}
                                    </p>
                                    @if (!empty($item['hint']))
                                        <p class="fb-print-hint">{{ $item['hint'] }}</p>
                                    @endif
                                    @if (!empty($item['note']))
                                        <p class="fb-print-note">{{ $item['note'] }}</p>
                                    @endif
                                    <table id="blank-{{ $item['path'] }}" class="fb-print-signature" role="presentation">
                                        <tr>
                                            <td style="width: 68%;">Signature</td>
                                            <td style="width: 4%; border-bottom: none;"></td>
                                            <td style="width: 28%;">Date</td>
                                        </tr>
                                    </table>
                                    @break

                                @case ('date_comb')
                                    <p class="fb-print-label">
                                        @if (!empty($item['number']))
                                            <span class="fb-print-number">{{ $item['number'] }}</span>
                                        @endif
                                        {{ $item['label'] }}
                                    </p>
                                    @if (!empty($item['hint']))
                                        <p class="fb-print-hint">{{ $item['hint'] }}</p>
                                    @endif
                                    @if (!empty($item['note']))
                                        <p class="fb-print-note">{{ $item['note'] }}</p>
                                    @endif
                                    <p class="fb-print-hint">Format: {{ implode(' / ', $item['datePattern']) }}</p>
                                    <div id="blank-{{ $item['path'] }}" class="fb-print-comb">
                                        @foreach ($item['datePattern'] as $segmentIndex => $segment)
                                            @if ($segmentIndex > 0)
                                                <span class="fb-print-comb-sep">/</span>
                                            @endif
                                            @for ($c = 0; $c < strlen($segment); $c++)
                                                <span class="fb-print-comb-cell"></span>
                                            @endfor
                                        @endforeach
                                    </div>
                                    @break

                                @case ('comb')
                                    <p class="fb-print-label">
                                        @if (!empty($item['number']))
                                            <span class="fb-print-number">{{ $item['number'] }}</span>
                                        @endif
                                        {{ $item['label'] }}
                                    </p>
                                    @if (!empty($item['hint']))
                                        <p class="fb-print-hint">{{ $item['hint'] }}</p>
                                    @endif
                                    @if (!empty($item['note']))
                                        <p class="fb-print-note">{{ $item['note'] }}</p>
                                    @endif
                                    <div id="blank-{{ $item['path'] }}" class="fb-print-comb">
                                        @for ($c = 0; $c < (int) $item['comb']; $c++)
                                            <span class="fb-print-comb-cell"></span>
                                        @endfor
                                    </div>
                                    @break

                                @case ('options_single')
                                    <fieldset id="blank-{{ $item['path'] }}" class="fb-print-fieldset">
                                        <legend class="fb-print-label">
                                            @if (!empty($item['number']))
                                                <span class="fb-print-number">{{ $item['number'] }}</span>
                                            @endif
                                            {{ $item['label'] }}
                                        </legend>
                                        @if (!empty($item['hint']))
                                            <p class="fb-print-hint">{{ $item['hint'] }}</p>
                                        @endif
                                        @if (!empty($item['note']))
                                            <p class="fb-print-note">{{ $item['note'] }}</p>
                                        @endif
                                        <ul class="fb-print-options">
                                            @foreach ($item['options'] as $opt)
                                                <li class="fb-print-option">
                                                    <span class="fb-print-marker-cell"><span class="fb-print-radio" aria-hidden="true"></span></span>
                                                    <span class="fb-print-option-label">{{ $opt['label'] }}</span>
                                                </li>
                                            @endforeach
                                        </ul>
                                    </fieldset>
                                    @break

                                @case ('options_multi')
                                    <fieldset id="blank-{{ $item['path'] }}" class="fb-print-fieldset">
                                        <legend class="fb-print-label">
                                            @if (!empty($item['number']))
                                                <span class="fb-print-number">{{ $item['number'] }}</span>
                                            @endif
                                            {{ $item['label'] }}
                                        </legend>
                                        @if (!empty($item['hint']))
                                            <p class="fb-print-hint">{{ $item['hint'] }}</p>
                                        @endif
                                        @if (!empty($item['note']))
                                            <p class="fb-print-note">{{ $item['note'] }}</p>
                                        @endif
                                        <ul class="fb-print-options">
                                            @foreach ($item['options'] as $opt)
                                                <li class="fb-print-option">
                                                    <span class="fb-print-marker-cell"><span class="fb-print-checkbox" aria-hidden="true"></span></span>
                                                    <span class="fb-print-option-label">{{ $opt['label'] }}</span>
                                                </li>
                                            @endforeach
                                        </ul>
                                    </fieldset>
                                    @break

                                @case ('textarea')
                                    <p class="fb-print-label">
                                        @if (!empty($item['number']))
                                            <span class="fb-print-number">{{ $item['number'] }}</span>
                                        @endif
                                        {{ $item['label'] }}
                                    </p>
                                    @if (!empty($item['hint']))
                                        <p class="fb-print-hint">{{ $item['hint'] }}</p>
                                    @endif
                                    @if (!empty($item['note']))
                                        <p class="fb-print-note">{{ $item['note'] }}</p>
                                    @endif
                                    <div id="blank-{{ $item['path'] }}" class="fb-print-textarea">
                                        @for ($line = 0; $line < (int) $item['lines']; $line++)
                                            <div class="fb-print-textarea-row"></div>
                                        @endfor
                                    </div>
                                    @break

                                @case ('repeater')
                                    @if (!empty($item['fields']))
                                        <table id="blank-{{ $item['path'] }}" class="fb-print-repeater-table">
                                            <caption>
                                                @if (!empty($item['number']))
                                                    <span class="fb-print-number">{{ $item['number'] }}</span>
                                                @endif
                                                {{ $item['label'] }}
                                            </caption>
                                            <thead>
                                                <tr>
                                                    @foreach ($item['fields'] as $subField)
                                                        <th scope="col">{{ $subField['label'] }}</th>
                                                    @endforeach
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @for ($row = 0; $row < (int) $item['rows']; $row++)
                                                    <tr>
                                                        @foreach ($item['fields'] as $subField)
                                                            <td></td>
                                                        @endforeach
                                                    </tr>
                                                @endfor
                                            </tbody>
                                        </table>
                                    @else
                                        <p class="fb-print-label">
                                            @if (!empty($item['number']))
                                                <span class="fb-print-number">{{ $item['number'] }}</span>
                                            @endif
                                            {{ $item['label'] }}
                                        </p>
                                    @endif
                                    @if (!empty($item['hint']))
                                        <p class="fb-print-hint">{{ $item['hint'] }}</p>
                                    @endif
                                    @if (!empty($item['note']))
                                        <p class="fb-print-note">{{ $item['note'] }}</p>
                                    @endif
                                    @break

                                @case ('number')
                                    <p class="fb-print-label">
                                        @if (!empty($item['number']))
                                            <span class="fb-print-number">{{ $item['number'] }}</span>
                                        @endif
                                        {{ $item['label'] }}
                                    </p>
                                    @if (!empty($item['hint']))
                                        <p class="fb-print-hint">{{ $item['hint'] }}</p>
                                    @endif
                                    @if (!empty($item['note']))
                                        <p class="fb-print-note">{{ $item['note'] }}</p>
                                    @endif
                                    <div id="blank-{{ $item['path'] }}" class="fb-print-line">
                                        @if (!empty($item['prefix']))
                                            <span class="fb-print-affix">{{ $item['prefix'] }}</span>
                                        @endif
                                        @if (!empty($item['suffix']))
                                            <span class="fb-print-affix" style="margin-inline-start: auto;">{{ $item['suffix'] }}</span>
                                        @endif
                                    </div>
                                    @break

                                @default
                                    <p class="fb-print-label">
                                        @if (!empty($item['number']))
                                            <span class="fb-print-number">{{ $item['number'] }}</span>
                                        @endif
                                        {{ $item['label'] }}
                                    </p>
                                    @if (!empty($item['hint']))
                                        <p class="fb-print-hint">{{ $item['hint'] }}</p>
                                    @endif
                                    @if (!empty($item['note']))
                                        <p class="fb-print-note">{{ $item['note'] }}</p>
                                    @endif
                                    @if ((int) ($item['lines'] ?? 1) > 1)
                                        <div id="blank-{{ $item['path'] }}" class="fb-print-textarea">
                                            @for ($line = 0; $line < (int) $item['lines']; $line++)
                                                <div class="fb-print-textarea-row"></div>
                                            @endfor
                                        </div>
                                    @else
                                        <div id="blank-{{ $item['path'] }}" class="fb-print-line">
                                            @if (!empty($item['prefix']))
                                                <span class="fb-print-affix">{{ $item['prefix'] }}</span>
                                            @endif
                                        </div>
                                    @endif
                            @endswitch
                        </li>
                    @endforeach
                </ol>
            </section>
        @endforeach
    </main>
</body>
</html>
