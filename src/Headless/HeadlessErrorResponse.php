<?php

declare(strict_types=1);

namespace Eidos\Forms\Headless;

use Eidos\Forms\Support\FormErrorCode;
use Illuminate\Http\JsonResponse;

final class HeadlessErrorResponse
{
    /**
     * Build the canonical E12 §2 headless error envelope:
     * `{ "error": { "code": "...", "message": "...", "details"?: { ... } } }`.
     *
     * @param  array<string, mixed>  $details
     * @param  array<string, string>  $headers
     */
    public static function make(
        FormErrorCode|string $code,
        string $message,
        int $status,
        array $details = [],
        array $headers = [],
        int $schemaFormat = HeadlessSchemaFormat::CURRENT,
    ): JsonResponse {
        $codeValue = $code instanceof FormErrorCode ? $code->value : $code;
        $error = [
            'code' => $codeValue,
            'message' => $message,
        ];

        if ($details !== []) {
            $error['details'] = $details;
        }

        $responseHeaders = [
            HeadlessSchemaFormat::HEADER => (string) $schemaFormat,
            'Cache-Control' => 'no-store',
            ...$headers,
        ];

        return new JsonResponse(['error' => $error], $status, $responseHeaders);
    }
}
