<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\DocumentConverter;

use Eidos\Forms\Contracts\DocumentConverterContract;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Support\WebhookUrlGuard;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\HttpClientException;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Converts office documents to PDF via Gotenberg's LibreOffice endpoint (`/forms/libreoffice/convert`).
 *
 * Reuses the strict SSRF protections of `GotenbergPdfDriver`: `WebhookUrlGuard`, DNS IP pinning
 * (`CURLOPT_RESOLVE`), disabled proxies (`CURLOPT_PROXY=''`), disabled redirects, and streaming caps.
 * Host deployments must run Gotenberg in an egress-isolated container with macros disabled.
 */
final class GotenbergConverter implements DocumentConverterContract
{
    private const string CONVERT_PATH = '/forms/libreoffice/convert';

    private const int STREAM_CHUNK_BYTES = 65_536;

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
        private readonly int $timeoutSeconds = 60,
        private readonly int $maxPdfBytes = 20_971_520,
        private readonly WebhookUrlGuard $urlGuard = new WebhookUrlGuard,
        private readonly ?HttpFactory $http = null,
    ) {}

    public function convert(array $document, string $targetFormat): array
    {
        $target = strtolower(trim($targetFormat));
        if ($target !== 'pdf') {
            throw new FormBuilderException(
                "Gotenberg converter only supports conversion to PDF, got [{$targetFormat}].",
                'unsupported_document_type',
                422,
            );
        }

        if (strtolower($document['extension']) === 'pdf') {
            return $document;
        }

        $baseUrl = $this->url !== null ? trim($this->url) : '';
        if ($baseUrl === '') {
            throw new FormBuilderException(
                'Gotenberg document converter URL is not configured.',
                'document_converter_not_configured',
                501,
            );
        }

        if (str_contains($baseUrl, '?') || str_contains($baseUrl, '#')) {
            throw new FormBuilderException(
                'Gotenberg document converter URL must not contain a query string or fragment.',
                'document_invalid_configuration',
                500,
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
                            'Converted PDF exceeds the maximum allowed size.',
                            'document_too_large',
                            413,
                        );
                    }

                    throw new FormBuilderException(
                        "Document conversion service failed with HTTP status {$status}.",
                        'document_conversion_failed',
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
                500,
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

        $safeUploadExt = preg_replace('/[^a-z0-9]/', '', strtolower($document['extension'])) ?: 'docx';
        $uploadFilename = 'input.'.$safeUploadExt;

        $request = $this->resolveHttpFactory()
            ->timeout($timeout)
            ->withoutRedirecting()
            ->withOptions($clientOptions)
            ->attach('files', $document['contents'], $uploadFilename);

        try {
            $response = $request->post($safe['url']);
        } catch (FormBuilderException $exception) {
            throw $exception;
        } catch (ConnectionException|HttpClientException|TransferException $exception) {
            $this->rethrowWrappedTransportException($exception);
        }

        $stream = $response->toPsrResponse()->getBody();
        try {
            $status = $response->status();
            if ($status >= 300 && $status < 400) {
                throw new FormBuilderException(
                    'Document conversion service returned a disallowed redirect response.',
                    'document_conversion_failed',
                    502,
                    ['status' => $status],
                );
            }

            if (! $response->successful()) {
                throw new FormBuilderException(
                    "Document conversion service failed with HTTP status {$status}.",
                    'document_conversion_failed',
                    502,
                    ['status' => $status],
                );
            }

            $contentLength = trim($response->header('Content-Length'));
            if ($contentLength !== '' && ctype_digit($contentLength) && (int) $contentLength > $maxPdfBytes) {
                throw new FormBuilderException(
                    'Converted PDF exceeds the maximum allowed size.',
                    'document_too_large',
                    413,
                );
            }

            $contentType = strtolower(trim($response->header('Content-Type')));
            if (! str_starts_with($contentType, 'application/pdf')) {
                throw new FormBuilderException(
                    'Document conversion service returned an unexpected content type.',
                    'document_conversion_failed',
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
                        'Converted PDF exceeds the maximum allowed size.',
                        'document_too_large',
                        413,
                    );
                }

                $body .= $chunk;
            }
        } catch (TransferException $exception) {
            throw new FormBuilderException(
                'Document conversion response stream could not be read.',
                'document_conversion_failed',
                502,
                ['exception' => $exception::class],
                $exception,
            );
        } finally {
            $stream->close();
        }

        if ($body === '' || ! str_starts_with($body, '%PDF-')) {
            throw new FormBuilderException(
                'Document conversion service returned an invalid PDF document.',
                'document_conversion_failed',
                502,
            );
        }

        $baseName = pathinfo($document['filename'], PATHINFO_FILENAME);

        return [
            'contents' => $body,
            'mime' => 'application/pdf',
            'extension' => 'pdf',
            'filename' => ($baseName !== '' ? $baseName : 'document').'.pdf',
        ];
    }

    private function rethrowWrappedTransportException(Throwable $exception): never
    {
        $previous = $exception->getPrevious();
        if ($previous instanceof FormBuilderException) {
            throw $previous;
        }

        throw new FormBuilderException(
            'Document conversion service could not be reached.',
            'document_conversion_failed',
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

        return IlluminateContainer::getInstance()->make(HttpFactory::class);
    }
}
