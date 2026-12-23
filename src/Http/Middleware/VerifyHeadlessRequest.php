<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Middleware;

use Closure;
use Eidos\Forms\Headless\HeadlessErrorResponse;
use Eidos\Forms\Headless\HeadlessRequestGuard;
use Eidos\Forms\Offline\OfflineSubmissionService;
use Eidos\Forms\Support\FormErrorCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces HeadlessRequestGuard invariants (opt-in registry, guard/abilities,
 * max payload cap, tenant context, and guest_headless: owner binding) on
 * shared package sub-routes mounted under the headless API prefix.
 */
final class VerifyHeadlessRequest
{
    public function __construct(
        private readonly HeadlessRequestGuard $guard,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string $mode = 'default'): Response
    {
        $formKey = $request->route('formKey');
        if (! is_string($formKey) || $formKey === '') {
            return HeadlessErrorResponse::make(
                FormErrorCode::FormNotFound,
                'The requested form could not be found.',
                Response::HTTP_NOT_FOUND,
            );
        }

        // Refresh allows expired-within-grace tokens validated by ContextRefreshController.
        // Uploads skip max_payload_kb here (TempUploadStore enforces per-field maxFileSizeKb)
        // and defer token verification when an offline-replay header is present.
        $isRefresh = $mode === 'refresh';
        $isUploads = $mode === 'uploads';
        $isOfflineReplayUpload = $isUploads && $this->isOfflineReplayUploadRequest($request);

        $prepared = $this->guard->prepare(
            request: $request,
            formKey: $formKey,
            requireContextToken: ! $isRefresh && ! $isOfflineReplayUpload,
            checkPayloadSize: ! $isUploads,
        );

        if ($prepared instanceof JsonResponse) {
            return $prepared;
        }

        return $next($request);
    }

    private function isOfflineReplayUploadRequest(Request $request): bool
    {
        if ($request->header(OfflineSubmissionService::REPLAY_HEADER) !== '1') {
            return false;
        }

        $config = $this->guard->resolveConfig();

        return $config !== null && $config->get('form-builder.integrations.offline.enabled', false) === true;
    }
}
