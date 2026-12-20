<?php

declare(strict_types=1);

namespace Eidos\Forms\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class PrecognitionResponse
{
    /**
     * Build a consistent Precognition validation response for controllers and form traits.
     *
     * @param  array{data: array<string, mixed>, errors: array<string, list<string>>, valid: bool}  $result
     */
    public static function make(Request $request, array $result): Response|JsonResponse
    {
        $headers = [
            'Precognition' => 'true',
            'Vary' => 'Precognition',
        ];

        $errorBag = self::sanitizeErrorBag($request->header('X-Inertia-Error-Bag'));
        if ($errorBag !== null) {
            $headers['X-Inertia-Error-Bag'] = $errorBag;
        }

        if ($result['valid']) {
            $headers['Precognition-Success'] = 'true';

            return new Response('', 204, $headers);
        }

        return new JsonResponse([
            'message' => self::summarizeErrors($result['errors']),
            'errors' => $result['errors'],
        ], 422, $headers);
    }

    public static function sanitizeErrorBag(mixed $raw): ?string
    {
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $cleaned = preg_replace('/[^a-zA-Z0-9_-]/', '', $raw);
        if (! is_string($cleaned) || $cleaned === '') {
            return null;
        }

        return substr($cleaned, 0, 120);
    }

    /**
     * @param  array<string, list<string>>  $errors
     */
    public static function summarizeErrors(array $errors): string
    {
        $first = null;
        $totalMessages = 0;

        foreach ($errors as $messages) {
            foreach ($messages as $message) {
                $first ??= $message;
                $totalMessages++;
            }
        }

        if ($first === null) {
            return 'The given data was invalid.';
        }

        $remaining = $totalMessages - 1;
        if ($remaining === 0) {
            return $first;
        }

        $plural = $remaining === 1 ? 'error' : 'errors';

        return "{$first} (and {$remaining} more {$plural}.)";
    }
}
