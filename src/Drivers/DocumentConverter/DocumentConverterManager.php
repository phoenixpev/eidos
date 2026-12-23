<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\DocumentConverter;

use Eidos\Forms\Contracts\DocumentConverterContract;
use Eidos\Forms\Support\WebhookUrlGuard;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Manager;

final class DocumentConverterManager extends Manager
{
    public function getDefaultDriver(): string
    {
        $driver = $this->config->get('form-builder.documents.converter', 'null');

        return is_string($driver) && trim($driver) !== '' ? trim($driver) : 'null';
    }

    public function createNullDriver(): DocumentConverterContract
    {
        return new NullDocumentConverter;
    }

    public function createGotenbergDriver(): DocumentConverterContract
    {
        $rawConfig = $this->config->get('form-builder.documents.converters.gotenberg', []);
        /** @var array<string, mixed> $gotenberg */
        $gotenberg = is_array($rawConfig) ? $rawConfig : [];

        $url = $this->nullableString($gotenberg['url'] ?? null);
        $allowHttp = ($gotenberg['allow_http'] ?? false) === true;
        $allowPrivateNetworks = ($gotenberg['allow_private_networks'] ?? false) === true;
        $allowedPorts = array_key_exists('allowed_ports', $gotenberg)
            ? $this->intList($gotenberg['allowed_ports'], [443, 3000])
            : [443, 3000];
        $allowedHosts = $this->stringList($gotenberg['allowed_hosts'] ?? []);
        $blockedCidrs = $this->stringList($gotenberg['blocked_cidrs'] ?? []);
        $timeout = $this->positiveInt(
            $gotenberg['timeout_seconds'] ?? $this->config->get('form-builder.documents.timeout_seconds', 60),
            60,
        );
        $maxPdfBytes = $this->positiveInt(
            $gotenberg['max_pdf_bytes'] ?? $this->config->get('form-builder.pdf.max_pdf_bytes', 20_971_520),
            20_971_520,
        );

        return new GotenbergConverter(
            url: $url,
            allowHttp: $allowHttp,
            allowPrivateNetworks: $allowPrivateNetworks,
            allowedPorts: $allowedPorts,
            allowedHosts: $allowedHosts,
            blockedCidrs: $blockedCidrs,
            timeoutSeconds: $timeout,
            maxPdfBytes: $maxPdfBytes,
            urlGuard: $this->container->make(WebhookUrlGuard::class),
            http: $this->container->make(HttpFactory::class),
        );
    }

    public function createLibreofficeDriver(): DocumentConverterContract
    {
        $binary = $this->config->get('form-builder.documents.converters.libreoffice.binary', 'soffice');
        $timeout = $this->config->get('form-builder.documents.timeout_seconds', 60);
        $maxPdfBytes = $this->config->get('form-builder.pdf.max_pdf_bytes', 20_971_520);

        return new LibreOfficeConverter(
            binary: is_string($binary) && trim($binary) !== '' ? trim($binary) : 'soffice',
            timeoutSeconds: is_numeric($timeout) && (int) $timeout > 0 ? (int) $timeout : 60,
            maxPdfBytes: is_numeric($maxPdfBytes) && (int) $maxPdfBytes > 0 ? (int) $maxPdfBytes : 20_971_520,
        );
    }

    private function nullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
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
