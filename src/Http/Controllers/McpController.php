<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Controllers;

use Eidos\Forms\Mcp\McpFormServer;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Symfony\Component\HttpFoundation\Response;

final class McpController
{
    private const DEFAULT_MAX_BODY_BYTES = 262_144;

    /** @var array<string, string> */
    public const SECURITY_HEADERS = [
        'Cache-Control' => 'no-store',
        'X-Content-Type-Options' => 'nosniff',
    ];

    public function __construct(
        private readonly McpFormServer $server,
        private readonly ConfigRepository $config,
    ) {}

    public function __invoke(Request $request): Response
    {
        if ($this->config->get('form-builder.mcp.enabled', false) !== true) {
            return new JsonResponse([
                'error' => 'mcp_disabled',
                'message' => self::translatedMessage(
                    'form-builder::form-builder.errors.mcp_disabled',
                    'The MCP server endpoint is not enabled.',
                ),
            ], 404, self::SECURITY_HEADERS);
        }

        if ($request->user() === null) {
            return new JsonResponse([
                'error' => 'mcp_unauthenticated',
                'message' => self::translatedMessage(
                    'form-builder::form-builder.errors.mcp_unauthenticated',
                    'Authentication is required to access the MCP endpoint.',
                ),
            ], 401, self::SECURITY_HEADERS);
        }

        $maxBytes = $this->maxBodyBytes();

        $contentLength = $request->headers->get('Content-Length');
        if (is_string($contentLength) && ctype_digit(trim($contentLength)) && (int) trim($contentLength) > $maxBytes) {
            return $this->payloadTooLargeResponse();
        }

        $rawBody = $request->getContent();
        if (strlen($rawBody) > $maxBytes) {
            return $this->payloadTooLargeResponse();
        }

        $responsePayload = $this->server->handleRaw($rawBody, $request);
        if ($responsePayload === null) {
            return new HttpResponse('', 204, self::SECURITY_HEADERS);
        }

        $status = 200;
        $error = $responsePayload['error'] ?? null;
        if (
            is_array($error)
            && isset($error['code'])
            && ($error['code'] === McpFormServer::ERROR_PARSE || $error['code'] === McpFormServer::ERROR_INVALID_REQUEST)
        ) {
            $status = 400;
        }

        return new JsonResponse($responsePayload, $status, self::SECURITY_HEADERS);
    }

    private function payloadTooLargeResponse(): JsonResponse
    {
        return new JsonResponse([
            'error' => 'mcp_payload_too_large',
            'message' => self::translatedMessage(
                'form-builder::form-builder.errors.mcp_payload_too_large',
                'The MCP request body exceeds the maximum allowed size.',
            ),
        ], 413, self::SECURITY_HEADERS);
    }

    private function maxBodyBytes(): int
    {
        $raw = $this->config->get('form-builder.mcp.max_body_bytes', self::DEFAULT_MAX_BODY_BYTES);

        if (is_int($raw) && $raw > 0) {
            return $raw;
        }

        if (is_numeric($raw) && (int) $raw > 0) {
            return (int) $raw;
        }

        return self::DEFAULT_MAX_BODY_BYTES;
    }

    public static function translatedMessage(string $key, string $fallback): string
    {
        $translated = trans($key);

        return is_string($translated) && $translated !== '' && $translated !== $key
            ? $translated
            : $fallback;
    }
}
