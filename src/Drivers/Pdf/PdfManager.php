<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Pdf;

use Eidos\Forms\Contracts\PdfDriverContract;
use Eidos\Forms\Support\WebhookUrlGuard;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Manager;

final class PdfManager extends Manager
{
    public function getDefaultDriver(): string
    {
        $driver = $this->config->get('form-builder.pdf.driver', 'null');

        return is_string($driver) && $driver !== '' ? $driver : 'null';
    }

    public function createNullDriver(): PdfDriverContract
    {
        return new NullPdfDriver;
    }

    public function createDompdfDriver(): PdfDriverContract
    {
        $enableRemote = $this->config->get('form-builder.pdf.dompdf.enable_remote', false) === true;
        $maxPdfBytes = $this->positiveInt(
            $this->config->get('form-builder.pdf.dompdf.max_pdf_bytes')
                ?? $this->config->get('form-builder.pdf.max_pdf_bytes', 20_971_520),
            20_971_520,
        );

        return new DompdfPdfDriver(
            enableRemote: $enableRemote,
            maxPdfBytes: $maxPdfBytes,
        );
    }

    public function createBrowsershotDriver(): PdfDriverContract
    {
        $nodeBinary = $this->nullableNonEmptyString($this->config->get('form-builder.pdf.browsershot.node_binary'));
        $npmBinary = $this->nullableNonEmptyString($this->config->get('form-builder.pdf.browsershot.npm_binary'));
        $chromePath = $this->nullableNonEmptyString($this->config->get('form-builder.pdf.browsershot.chrome_path'));
        $noSandbox = $this->config->get('form-builder.pdf.browsershot.no_sandbox', false) === true;
        $timeoutSeconds = $this->positiveInt(
            $this->config->get('form-builder.pdf.browsershot.timeout_seconds')
                ?? $this->config->get('form-builder.pdf.timeout_seconds', 30),
            30,
        );
        $maxPdfBytes = $this->positiveInt(
            $this->config->get('form-builder.pdf.browsershot.max_pdf_bytes')
                ?? $this->config->get('form-builder.pdf.max_pdf_bytes', 20_971_520),
            20_971_520,
        );

        return new BrowsershotPdfDriver(
            nodeBinary: $nodeBinary,
            npmBinary: $npmBinary,
            chromePath: $chromePath,
            noSandbox: $noSandbox,
            timeoutSeconds: $timeoutSeconds,
            maxPdfBytes: $maxPdfBytes,
        );
    }

    public function createGotenbergDriver(): PdfDriverContract
    {
        $rawConfig = $this->config->get('form-builder.pdf.gotenberg', []);
        /** @var array<string, mixed> $gotenberg */
        $gotenberg = is_array($rawConfig) ? $rawConfig : [];

        $url = $this->nullableNonEmptyString($gotenberg['url'] ?? null);
        $allowHttp = ($gotenberg['allow_http'] ?? false) === true;
        $allowPrivateNetworks = ($gotenberg['allow_private_networks'] ?? false) === true;
        $allowedPorts = array_key_exists('allowed_ports', $gotenberg)
            ? $this->intList($gotenberg['allowed_ports'], [443, 3000])
            : [443, 3000];
        $allowedHosts = $this->stringList($gotenberg['allowed_hosts'] ?? []);
        $blockedCidrs = $this->stringList($gotenberg['blocked_cidrs'] ?? []);
        $timeoutSeconds = $this->positiveInt(
            $gotenberg['timeout_seconds'] ?? $this->config->get('form-builder.pdf.timeout_seconds', 30),
            30,
        );
        $maxPdfBytes = $this->positiveInt(
            $gotenberg['max_pdf_bytes'] ?? $this->config->get('form-builder.pdf.max_pdf_bytes', 20_971_520),
            20_971_520,
        );

        $urlGuard = $this->container->make(WebhookUrlGuard::class);
        $http = $this->container->make(HttpFactory::class);

        return new GotenbergPdfDriver(
            url: $url,
            allowHttp: $allowHttp,
            allowPrivateNetworks: $allowPrivateNetworks,
            allowedPorts: $allowedPorts,
            allowedHosts: $allowedHosts,
            blockedCidrs: $blockedCidrs,
            timeoutSeconds: $timeoutSeconds,
            maxPdfBytes: $maxPdfBytes,
            urlGuard: $urlGuard,
            http: $http,
        );
    }

    private function positiveInt(mixed $value, int $default): int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }

        if (is_numeric($value) && (int) $value > 0) {
            return (int) $value;
        }

        return $default;
    }

    private function nullableNonEmptyString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * @param  list<int>  $default
     * @return list<int>
     */
    private function intList(mixed $value, array $default): array
    {
        if (! is_array($value)) {
            return $default;
        }

        $ports = [];
        foreach ($value as $entry) {
            if (is_int($entry) && $entry >= 1 && $entry <= 65535) {
                $ports[] = $entry;
            }
        }

        return $ports;
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $items = [];
        foreach ($value as $entry) {
            if (is_string($entry) && trim($entry) !== '') {
                $items[] = trim($entry);
            }
        }

        return $items;
    }
}
