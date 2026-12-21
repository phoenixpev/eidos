<?php

declare(strict_types=1);

namespace Eidos\Forms\Support;

use Eidos\Forms\Validation\SoftValidator;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use stdClass;

final class PrecognitionResponse
{
    public const FEEDBACK_HEADER = 'X-Form-Precognition-Feedback';

    public const MAX_FEEDBACK_HEADER_BYTES = 4096;

    /**
     * Build a consistent Precognition validation response for controllers and form traits.
     *
     * @param  array{
     *     data: array<string, mixed>,
     *     errors: array<string, list<string>>,
     *     valid: bool,
     *     warnings?: array<string, list<string>>,
     *     requiredWarnings?: list<string>,
     *     positive?: array<string, string>,
     *     info?: array<string, string>,
     *     actionableErrors?: array<string, list<array{message: string, action: array{label: string, url: string|null, method: string, event: string|null, external: bool}|null}>>,
     * }  $result
     */
    public static function make(
        Request $request,
        array $result,
        ?int $maxHeaderBytes = null,
        ?string $formId = null,
    ): Response|JsonResponse {
        $headers = [
            'Precognition' => 'true',
            'Vary' => 'Precognition',
        ];

        $errorBag = self::sanitizeErrorBag($request->header('X-Inertia-Error-Bag'));
        if ($errorBag !== null) {
            $headers['X-Inertia-Error-Bag'] = $errorBag;
        }

        $warnings = $result['warnings'] ?? [];
        $requiredWarnings = $result['requiredWarnings'] ?? [];
        $positive = $result['positive'] ?? [];
        $info = $result['info'] ?? [];
        $actionableErrors = $result['actionableErrors'] ?? [];

        if ($result['valid']) {
            $headers['Precognition-Success'] = 'true';

            $effectiveMaxBytes = $maxHeaderBytes !== null
                ? min(self::MAX_FEEDBACK_HEADER_BYTES, max(1, $maxHeaderBytes))
                : self::resolveConfiguredMaxHeaderBytes();

            $encoded = self::encodeFeedbackHeader([
                'warnings' => $warnings,
                'requiredWarnings' => $requiredWarnings,
                'positive' => $positive,
                'info' => $info,
            ], $effectiveMaxBytes);

            if ($encoded['header'] !== null) {
                $headers[self::FEEDBACK_HEADER] = $encoded['header'];
            }

            if ($encoded['truncated'] || $encoded['omitted']) {
                self::logHeaderTruncation($formId, $encoded, $effectiveMaxBytes);
            }

            return new Response('', 204, $headers);
        }

        return new JsonResponse([
            'message' => self::summarizeErrors($result['errors']),
            'errors' => $result['errors'] === [] ? new stdClass : $result['errors'],
            'warnings' => $warnings === [] ? new stdClass : $warnings,
            'requiredWarnings' => $requiredWarnings,
            'positive' => $positive === [] ? new stdClass : $positive,
            'info' => $info === [] ? new stdClass : $info,
            'actionableErrors' => $actionableErrors === [] ? new stdClass : $actionableErrors,
        ], 422, $headers);
    }

    /**
     * Encode feedback payload into UTF-8-safe RFC 4648 Base64 JSON within $maxBytes,
     * or return null if empty or impossible to fit after deterministic truncation.
     *
     * @param  array{
     *     warnings?: array<string, list<string>>,
     *     requiredWarnings?: list<string>,
     *     positive?: array<string, string>,
     *     info?: array<string, string>,
     * }  $feedback
     * @return array{header: string|null, truncated: bool, omitted: bool, originalBytes: int, finalBytes: int, droppedBuckets: list<string>}
     */
    public static function encodeFeedbackHeader(array $feedback, int $maxBytes = self::MAX_FEEDBACK_HEADER_BYTES): array
    {
        $effectiveMax = min(self::MAX_FEEDBACK_HEADER_BYTES, max(0, $maxBytes));

        /** @var array<string, list<string>> $warnings */
        $warnings = [];
        foreach ($feedback['warnings'] ?? [] as $path => $messages) {
            if ($path === '') {
                continue;
            }

            $normalized = array_values(array_filter(
                $messages,
                static fn (string $msg): bool => $msg !== '',
            ));
            if ($normalized !== []) {
                $warnings[$path] = $normalized;
            }
        }

        /** @var list<string> $requiredWarnings */
        $requiredWarnings = [];
        foreach ($feedback['requiredWarnings'] ?? [] as $token) {
            if ($token !== '') {
                $requiredWarnings[] = $token;
            }
        }

        /** @var array<string, string> $positive */
        $positive = [];
        foreach ($feedback['positive'] ?? [] as $path => $message) {
            if ($path !== '' && $message !== '') {
                $positive[$path] = $message;
            }
        }

        /** @var array<string, string> $info */
        $info = [];
        foreach ($feedback['info'] ?? [] as $path => $message) {
            if ($path !== '' && $message !== '') {
                $info[$path] = $message;
            }
        }

        /** @var array<string, mixed> $candidate */
        $candidate = [];
        if ($warnings !== []) {
            $candidate['warnings'] = $warnings;
        }
        if ($requiredWarnings !== []) {
            $candidate['requiredWarnings'] = $requiredWarnings;
        }
        if ($positive !== []) {
            $candidate['positive'] = $positive;
        }
        if ($info !== []) {
            $candidate['info'] = $info;
        }

        if ($candidate === []) {
            return [
                'header' => null,
                'truncated' => false,
                'omitted' => false,
                'originalBytes' => 0,
                'finalBytes' => 0,
                'droppedBuckets' => [],
            ];
        }

        $encoded = self::base64JsonEncode($candidate);
        $originalBytes = strlen($encoded);
        if ($originalBytes <= $effectiveMax) {
            return [
                'header' => $encoded,
                'truncated' => false,
                'omitted' => false,
                'originalBytes' => $originalBytes,
                'finalBytes' => $originalBytes,
                'droppedBuckets' => [],
            ];
        }

        $candidate['truncated'] = true;
        /** @var list<string> $droppedBuckets */
        $droppedBuckets = [];
        $markDropped = static function (string $bucket) use (&$droppedBuckets): void {
            if (! in_array($bucket, $droppedBuckets, true)) {
                $droppedBuckets[] = $bucket;
            }
        };

        // Step 1: Trim `info` tail-first.
        if (isset($candidate['info']) && is_array($candidate['info'])) {
            /** @var array<string, string> $infoBucket */
            $infoBucket = $candidate['info'];
            while ($infoBucket !== []) {
                array_pop($infoBucket);
                $markDropped('info');
                if ($infoBucket === []) {
                    unset($candidate['info']);
                } else {
                    $candidate['info'] = $infoBucket;
                }

                if (self::hasFeedbackBucket($candidate)) {
                    $encoded = self::base64JsonEncode($candidate);
                    if (strlen($encoded) <= $effectiveMax) {
                        return [
                            'header' => $encoded,
                            'truncated' => true,
                            'omitted' => false,
                            'originalBytes' => $originalBytes,
                            'finalBytes' => strlen($encoded),
                            'droppedBuckets' => $droppedBuckets,
                        ];
                    }
                }
            }
        }

        // Step 2: Trim `positive` tail-first.
        if (isset($candidate['positive']) && is_array($candidate['positive'])) {
            /** @var array<string, string> $positiveBucket */
            $positiveBucket = $candidate['positive'];
            while ($positiveBucket !== []) {
                array_pop($positiveBucket);
                $markDropped('positive');
                if ($positiveBucket === []) {
                    unset($candidate['positive']);
                } else {
                    $candidate['positive'] = $positiveBucket;
                }

                if (self::hasFeedbackBucket($candidate)) {
                    $encoded = self::base64JsonEncode($candidate);
                    if (strlen($encoded) <= $effectiveMax) {
                        return [
                            'header' => $encoded,
                            'truncated' => true,
                            'omitted' => false,
                            'originalBytes' => $originalBytes,
                            'finalBytes' => strlen($encoded),
                            'droppedBuckets' => $droppedBuckets,
                        ];
                    }
                }
            }
        }

        // Step 3: Prune orphaned requiredWarnings tokens against exact (path, message) membership,
        // then trim `warnings` tail-first, keep only the first message of the sole remaining warning,
        // and finally truncate that message on a UTF-8 boundary (stripping its token for informed consent).
        if (! isset($candidate['warnings']) && isset($candidate['requiredWarnings'])) {
            self::syncRequiredWarnings($candidate, []);

            if (self::hasFeedbackBucket($candidate)) {
                $encoded = self::base64JsonEncode($candidate);
                if (strlen($encoded) <= $effectiveMax) {
                    return [
                        'header' => $encoded,
                        'truncated' => true,
                        'omitted' => false,
                        'originalBytes' => $originalBytes,
                        'finalBytes' => strlen($encoded),
                        'droppedBuckets' => $droppedBuckets,
                    ];
                }
            }
        }

        if (isset($candidate['warnings']) && is_array($candidate['warnings'])) {
            /** @var array<string, list<string>> $warningBucket */
            $warningBucket = $candidate['warnings'];
            /** @var list<string> $tokenBucket */
            $tokenBucket = isset($candidate['requiredWarnings']) && is_array($candidate['requiredWarnings'])
                ? array_values($candidate['requiredWarnings'])
                : [];

            /** @var array<string, true> $validTokens */
            $validTokens = [];
            foreach ($warningBucket as $path => $messages) {
                foreach ($messages as $message) {
                    $validTokens[SoftValidator::tokenFor($path, $message)] = true;
                }
            }

            // Never leave orphaned tokens that do not match an exact remaining (path, message) pair.
            $prunedTokenBucket = array_values(array_filter(
                $tokenBucket,
                static fn (string $token): bool => isset($validTokens[$token]),
            ));
            $tokensPruned = count($prunedTokenBucket) !== count($tokenBucket);
            $tokenBucket = $prunedTokenBucket;
            self::syncRequiredWarnings($candidate, $tokenBucket);

            if ($tokensPruned && self::hasFeedbackBucket($candidate)) {
                $encoded = self::base64JsonEncode($candidate);
                if (strlen($encoded) <= $effectiveMax) {
                    return [
                        'header' => $encoded,
                        'truncated' => true,
                        'omitted' => false,
                        'originalBytes' => $originalBytes,
                        'finalBytes' => strlen($encoded),
                        'droppedBuckets' => $droppedBuckets,
                    ];
                }
            }

            while (count($warningBucket) > 1) {
                $lastKey = array_key_last($warningBucket);

                unset($warningBucket[$lastKey]);
                $tokenBucket = array_values(array_filter(
                    $tokenBucket,
                    static fn (string $token): bool => SoftValidator::extractPathFromToken($token) !== $lastKey,
                ));
                $candidate['warnings'] = $warningBucket;
                self::syncRequiredWarnings($candidate, $tokenBucket);
                $markDropped('warnings');

                $encoded = self::base64JsonEncode($candidate);
                if (strlen($encoded) <= $effectiveMax) {
                    return [
                        'header' => $encoded,
                        'truncated' => true,
                        'omitted' => false,
                        'originalBytes' => $originalBytes,
                        'finalBytes' => strlen($encoded),
                        'droppedBuckets' => $droppedBuckets,
                    ];
                }
            }

            if (count($warningBucket) === 1) {
                $onlyKey = array_key_last($warningBucket);
                $messages = $warningBucket[$onlyKey];
                $firstMessage = $messages[0] ?? '';

                if (count($messages) > 1) {
                    $keptToken = SoftValidator::tokenFor($onlyKey, $firstMessage);
                    $tokenBucket = array_values(array_filter(
                        $tokenBucket,
                        static fn (string $token): bool => $token === $keptToken,
                    ));
                    $warningBucket[$onlyKey] = [$firstMessage];
                    $candidate['warnings'] = $warningBucket;
                    self::syncRequiredWarnings($candidate, $tokenBucket);
                    $markDropped('warnings');

                    $encoded = self::base64JsonEncode($candidate);
                    if (strlen($encoded) <= $effectiveMax) {
                        return [
                            'header' => $encoded,
                            'truncated' => true,
                            'omitted' => false,
                            'originalBytes' => $originalBytes,
                            'finalBytes' => strlen($encoded),
                            'droppedBuckets' => $droppedBuckets,
                        ];
                    }
                }

                $charLength = mb_strlen($firstMessage, 'UTF-8');
                $minChars = 16;

                if ($charLength > $minChars) {
                    $markDropped('warnings');
                    // Informed consent: never emit an acknowledgement token for a truncated warning message.
                    self::syncRequiredWarnings($candidate, []);
                    $low = $minChars;
                    $high = $charLength - 1;
                    $bestEncoded = null;

                    while ($low <= $high) {
                        $mid = intdiv($low + $high, 2);
                        $snippet = rtrim(mb_substr($firstMessage, 0, $mid, 'UTF-8')).'…';
                        $warningBucket[$onlyKey] = [$snippet];
                        $candidate['warnings'] = $warningBucket;
                        $attempt = self::base64JsonEncode($candidate);

                        if (strlen($attempt) <= $effectiveMax) {
                            $bestEncoded = $attempt;
                            $low = $mid + 1;
                        } else {
                            $high = $mid - 1;
                        }
                    }

                    if ($bestEncoded !== null) {
                        return [
                            'header' => $bestEncoded,
                            'truncated' => true,
                            'omitted' => false,
                            'originalBytes' => $originalBytes,
                            'finalBytes' => strlen($bestEncoded),
                            'droppedBuckets' => $droppedBuckets,
                        ];
                    }
                }
            }

            $markDropped('warnings');
        }

        // Step 4: Complete omission fallback when even minimum payload cannot fit.
        return [
            'header' => null,
            'truncated' => true,
            'omitted' => true,
            'originalBytes' => $originalBytes,
            'finalBytes' => 0,
            'droppedBuckets' => $droppedBuckets,
        ];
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

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function base64JsonEncode(array $payload): string
    {
        return base64_encode(
            json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @param  array<string, mixed>  $candidate
     */
    private static function hasFeedbackBucket(array $candidate): bool
    {
        return isset($candidate['warnings'])
            || isset($candidate['positive'])
            || isset($candidate['info']);
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @param  list<string>  $tokens
     */
    private static function syncRequiredWarnings(array &$candidate, array $tokens): void
    {
        if ($tokens === []) {
            unset($candidate['requiredWarnings']);

            return;
        }

        $candidate['requiredWarnings'] = $tokens;
    }

    private static function resolveConfiguredMaxHeaderBytes(): int
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return self::MAX_FEEDBACK_HEADER_BYTES;
        }

        $config = $container->make('config');

        $raw = $config->get('form-builder.validation.precognition_feedback_max_bytes', self::MAX_FEEDBACK_HEADER_BYTES);
        $configured = is_int($raw) ? $raw : (is_numeric($raw) ? (int) $raw : self::MAX_FEEDBACK_HEADER_BYTES);

        return min(self::MAX_FEEDBACK_HEADER_BYTES, max(256, $configured));
    }

    /**
     * @param  array{header: string|null, truncated: bool, omitted: bool, originalBytes: int, finalBytes: int, droppedBuckets: list<string>}  $encoded
     */
    private static function logHeaderTruncation(?string $formId, array $encoded, int $maxBytes): void
    {
        try {
            $container = IlluminateContainer::getInstance();
            if (! $container->bound('log')) {
                return;
            }

            Log::warning('Precognition feedback header exceeded byte cap and was truncated or omitted.', [
                'form_id' => $formId,
                'original_bytes' => $encoded['originalBytes'],
                'final_bytes' => $encoded['finalBytes'],
                'max_bytes' => $maxBytes,
                'omitted' => $encoded['omitted'],
                'dropped_buckets' => $encoded['droppedBuckets'],
            ]);
        } catch (\Throwable) {
            // Logging failure must never break the 204 Precognition response.
        }
    }
}
