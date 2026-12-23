<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Middleware;

use Closure;
use Eidos\Forms\Support\FormErrorCode;
use Eidos\Forms\Webhooks\WebhookSignature;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class VerifyWebhookSignature
{
    public function __construct(
        private readonly ConfigRepository $config,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string ...$secretConfigKeys): Response
    {
        $secrets = [];
        foreach ($secretConfigKeys as $configKey) {
            $value = $this->config->get($configKey);
            if (is_string($value) && $value !== '') {
                $secrets[] = $value;
            } elseif (is_array($value)) {
                foreach ($value as $item) {
                    if (is_string($item) && $item !== '') {
                        $secrets[] = $item;
                    }
                }
            }
        }

        if ($secrets === []) {
            return new JsonResponse([
                'error' => FormErrorCode::Forbidden->value,
                'code' => FormErrorCode::Forbidden->value,
                'message' => 'Webhook signing secret is not configured.',
            ], 403);
        }

        $headerName = $this->config->get('form-builder.integrations.webhooks.signature_header', WebhookSignature::HEADER);
        $signatureHeaderName = is_string($headerName) && $headerName !== '' ? $headerName : WebhookSignature::HEADER;

        $toleranceRaw = $this->config->get('form-builder.integrations.webhooks.timestamp_tolerance_seconds', 300);
        $tolerance = is_int($toleranceRaw) && $toleranceRaw >= 0 ? $toleranceRaw : 300;

        $rawSignature = $request->header($signatureHeaderName);
        $rawTimestamp = $request->header(WebhookSignature::TIMESTAMP_HEADER);

        $signature = is_string($rawSignature) ? $rawSignature : null;
        $timestamp = is_string($rawTimestamp) ? $rawTimestamp : null;

        if (! WebhookSignature::verify($request->getContent(), $signature, $timestamp, $secrets, $tolerance)) {
            return new JsonResponse([
                'error' => FormErrorCode::Forbidden->value,
                'code' => FormErrorCode::Forbidden->value,
                'message' => 'Invalid or expired webhook signature.',
            ], 403);
        }

        return $next($request);
    }
}
