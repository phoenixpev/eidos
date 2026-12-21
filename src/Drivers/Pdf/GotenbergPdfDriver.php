<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Pdf;

use Eidos\Forms\Contracts\PdfDriverContract;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Exceptions\PdfDriverNotConfiguredException;
use Eidos\Forms\Support\WebhookUrlGuard;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\HttpClientException;
use Psr\Http\Message\ResponseInterface;
use Throwable;

final class GotenbergPdfDriver implements PdfDriverContract
{
    private const CONVERT_PATH = '/forms/chromium/convert/html';

    private const STREAM_CHUNK_BYTES = 65_536;

    /** @var array<string, array{width: float, height: float}> */
    private const PAPER_INCHES = [
        'a3' => ['width' => 11.69, 'height' => 16.54],
        'a4' => ['width' => 8.27, 'height' => 11.69],
        'a5' => ['width' => 5.83, 'height' => 8.27],
        'letter' => ['width' => 8.5, 'height' => 11.0],
        'legal' => ['width' => 8.5, 'height' => 14.0],
        'tabloid' => ['width' => 11.0, 'height' => 17.0],
    ];

    /**
     * @param  list<int>  $allowedPorts
     * @param  list<string>  $allowedHosts
     * @param  list<string>  $blockedCidrs
     */
    public function __construct(
        private readonly ?string $url = null,
        private readonly bool $allowHttp = false,
        private readonly bool $allowPrivateNetworks = false,
        private readonly array $allowedPorts = [443, 3000],
        private readonly array $allowedHosts = [],
        private readonly array $blockedCidrs = [],
        private readonly int $timeoutSeconds = 30,
        private readonly int $maxPdfBytes = 20_971_520,
        private readonly WebhookUrlGuard $urlGuard = new WebhookUrlGuard,
        private readonly ?HttpFactory $http = null,
    ) {}

    public function render(string $html, PdfOptions $options): string
    {
        $baseUrl = $this->url !== null ? trim($this->url) : '';
        if ($baseUrl === '') {
            throw new PdfDriverNotConfiguredException(
                'Gotenberg PDF driver URL is not configured. Set [form-builder.pdf.gotenberg.url] in config/form-builder.php.',
            );
        }

        if (str_contains($baseUrl, '?') || str_contains($baseUrl, '#')) {
            throw new FormBuilderException(
                'Gotenberg PDF driver URL must not contain a query string or fragment.',
                'pdf_invalid_configuration',
            );
        }

        $endpoint = rtrim($baseUrl, '/').self::CONVERT_PATH;

        $safe = $this->urlGuard->assertSafe($endpoint, [
            'allow_http' => $this->allowHttp,
            'allow_private_networks' => $this->allowPrivateNetworks,
            'allowed_ports' => $this->allowedPorts,
            'allowed_hosts' => $this->allowedHosts,
            'blocked_cidrs' => $this->blockedCidrs,
        ]);

        $timeout = max(1, min(300, $this->timeoutSeconds));
        $maxPdfBytes = max(1, $this->maxPdfBytes);

        $clientOptions = [
            'allow_redirects' => false,
            'timeout' => $timeout,
            'connect_timeout' => min(15, $timeout),
            'proxy' => '',
            'stream' => true,
            'on_headers' => static function (ResponseInterface $psrResponse) use ($maxPdfBytes): void {
                $status = $psrResponse->getStatusCode();
                if ($status >= 300 && $status < 400) {
                    return;
                }

                $contentLength = trim($psrResponse->getHeaderLine('Content-Length'));
                if ($contentLength !== '' && ctype_digit($contentLength) && (int) $contentLength > $maxPdfBytes) {
                    if ($status >= 200 && $status < 300) {
                        throw new FormBuilderException(
                            'Generated PDF exceeds the maximum allowed size.',
                            'pdf_too_large',
                            413,
                        );
                    }

                    throw new FormBuilderException(
                        "PDF rendering service failed with HTTP status {$status}.",
                        'pdf_render_failed',
                        502,
                        ['status' => $status],
                    );
                }
            },
        ];

        $isIpLiteral = filter_var($safe['host'], FILTER_VALIDATE_IP) !== false;
        $hasCurlConstants = defined('CURLOPT_RESOLVE') && defined('CURLOPT_PROXY');

        if (! $isIpLiteral && ! $hasCurlConstants) {
            throw new FormBuilderException(
                'The cURL extension is required for SSRF-safe Gotenberg DNS IP pinning.',
                'curl_extension_required',
            );
        }

        if ($hasCurlConstants) {
            $curlOptions = [
                CURLOPT_PROXY => '',
            ];

            if (! $isIpLiteral) {
                $formattedHost = str_contains($safe['host'], ':') ? "[{$safe['host']}]" : $safe['host'];
                $formattedIp = str_contains($safe['pinnedIp'], ':') ? "[{$safe['pinnedIp']}]" : $safe['pinnedIp'];
                $curlOptions[CURLOPT_RESOLVE] = ["{$formattedHost}:{$safe['port']}:{$formattedIp}"];
            }

            $clientOptions['curl'] = $curlOptions;
        }

        $paper = self::PAPER_INCHES[strtolower($options->paper)] ?? self::PAPER_INCHES['a4'];
        $margins = $options->normalizedMargins();

        $fields = [
            'paperWidth' => (string) $paper['width'],
            'paperHeight' => (string) $paper['height'],
            'marginTop' => (string) round($margins['top'] / 25.4, 3),
            'marginRight' => (string) round($margins['right'] / 25.4, 3),
            'marginBottom' => (string) round($margins['bottom'] / 25.4, 3),
            'marginLeft' => (string) round($margins['left'] / 25.4, 3),
            'landscape' => $options->isLandscape() ? 'true' : 'false',
            'printBackground' => 'true',
        ];

        $request = $this->resolveHttpFactory()
            ->timeout($timeout)
            ->withoutRedirecting()
            ->withOptions($clientOptions)
            ->attach('files', $html, 'index.html');

        if ($options->headerHtml !== null && $options->headerHtml !== '') {
            $request = $request->attach('files', $options->headerHtml, 'header.html');
        }

        if ($options->footerHtml !== null && $options->footerHtml !== '') {
            $request = $request->attach('files', $options->footerHtml, 'footer.html');
        }

        try {
            $response = $request->post($safe['url'], $fields);
        } catch (FormBuilderException $exception) {
            throw $exception;
        } catch (ConnectionException $exception) {
            $this->rethrowWrappedTransportException($exception);
        } catch (HttpClientException|TransferException $exception) {
            $this->rethrowWrappedTransportException($exception);
        }

        $stream = $response->toPsrResponse()->getBody();
        try {
            $status = $response->status();
            if ($status >= 300 && $status < 400) {
                throw new FormBuilderException(
                    'PDF rendering service returned a disallowed redirect response.',
                    'pdf_render_failed',
                    502,
                    ['status' => $status],
                );
            }

            if (! $response->successful()) {
                throw new FormBuilderException(
                    "PDF rendering service failed with HTTP status {$status}.",
                    'pdf_render_failed',
                    502,
                    ['status' => $status],
                );
            }

            $contentLength = trim($response->header('Content-Length'));
            if ($contentLength !== '' && ctype_digit($contentLength) && (int) $contentLength > $maxPdfBytes) {
                throw new FormBuilderException(
                    'Generated PDF exceeds the maximum allowed size.',
                    'pdf_too_large',
                    413,
                );
            }

            $contentType = strtolower(trim($response->header('Content-Type')));
            if (! str_starts_with($contentType, 'application/pdf')) {
                throw new FormBuilderException(
                    'PDF rendering service returned an unexpected content type.',
                    'pdf_render_failed',
                    502,
                    ['status' => $status],
                );
            }

            $body = '';
            while (! $stream->eof()) {
                $chunk = $stream->read(self::STREAM_CHUNK_BYTES);
                if ($chunk === '') {
                    break;
                }

                if (strlen($body) + strlen($chunk) > $maxPdfBytes) {
                    throw new FormBuilderException(
                        'Generated PDF exceeds the maximum allowed size.',
                        'pdf_too_large',
                        413,
                    );
                }

                $body .= $chunk;
            }
        } catch (TransferException $exception) {
            throw new FormBuilderException(
                'PDF rendering service stream could not be read.',
                'pdf_render_failed',
                502,
                ['exception' => $exception::class],
                $exception,
            );
        } finally {
            $stream->close();
        }

        if ($body === '') {
            throw new FormBuilderException(
                'PDF rendering service returned an empty response.',
                'pdf_render_failed',
                502,
            );
        }

        if (! str_starts_with($body, '%PDF-')) {
            throw new FormBuilderException(
                'PDF rendering service returned an invalid PDF document.',
                'pdf_render_failed',
                502,
            );
        }

        return $body;
    }

    private function rethrowWrappedTransportException(Throwable $exception): never
    {
        $previous = $exception->getPrevious();
        if ($previous instanceof FormBuilderException) {
            throw $previous;
        }

        throw new FormBuilderException(
            'PDF rendering service could not be reached.',
            'pdf_render_failed',
            502,
            ['exception' => $exception::class],
            $exception,
        );
    }

    private function resolveHttpFactory(): HttpFactory
    {
        if ($this->http !== null) {
            return $this->http;
        }

        $container = IlluminateContainer::getInstance();

        return $container->make(HttpFactory::class);
    }
}
