<?php

declare(strict_types=1);

use Eidos\Forms\Http\Controllers\AccessUnlockController;
use Eidos\Forms\Http\Controllers\AddressLookupController;
use Eidos\Forms\Http\Controllers\Admin\AnalyticsController;
use Eidos\Forms\Http\Controllers\Admin\IntegrationConnectionController;
use Eidos\Forms\Http\Controllers\Admin\IntegrationDeliveryController;
use Eidos\Forms\Http\Controllers\Admin\IntegrationEndpointController;
use Eidos\Forms\Http\Controllers\Admin\IntegrationOAuthController;
use Eidos\Forms\Http\Controllers\Admin\PrivacyAccessLogController;
use Eidos\Forms\Http\Controllers\Admin\PrivacyDsrController;
use Eidos\Forms\Http\Controllers\Admin\PrivacyHoldController;
use Eidos\Forms\Http\Controllers\Admin\PrivacyRetentionController;
use Eidos\Forms\Http\Controllers\Admin\SubmissionDocumentController;
use Eidos\Forms\Http\Controllers\Admin\SubmissionEnvelopeController;
use Eidos\Forms\Http\Controllers\Admin\SubmissionNotificationController;
use Eidos\Forms\Http\Controllers\Ai\ClassifyController;
use Eidos\Forms\Http\Controllers\AutosaveController;
use Eidos\Forms\Http\Controllers\BlankPrintController;
use Eidos\Forms\Http\Controllers\BotVerificationController;
use Eidos\Forms\Http\Controllers\CapacityController;
use Eidos\Forms\Http\Controllers\ConflictController;
use Eidos\Forms\Http\Controllers\ContextRefreshController;
use Eidos\Forms\Http\Controllers\DeferredSubmissionStatusController;
use Eidos\Forms\Http\Controllers\DestinationFileDownloadController;
use Eidos\Forms\Http\Controllers\Dev\PreviewAsController;
use Eidos\Forms\Http\Controllers\DraftController;
use Eidos\Forms\Http\Controllers\DraftHandoffController;
use Eidos\Forms\Http\Controllers\EmbedController;
use Eidos\Forms\Http\Controllers\FieldRevealController;
use Eidos\Forms\Http\Controllers\FieldVerificationController;
use Eidos\Forms\Http\Controllers\FilterPresetController;
use Eidos\Forms\Http\Controllers\GeocodeController;
use Eidos\Forms\Http\Controllers\GuestFormController;
use Eidos\Forms\Http\Controllers\GuestResumeController;
use Eidos\Forms\Http\Controllers\Headless\HeadlessFormsController;
use Eidos\Forms\Http\Controllers\Headless\HeadlessLookupController;
use Eidos\Forms\Http\Controllers\Headless\HeadlessOptionsController;
use Eidos\Forms\Http\Controllers\Headless\HeadlessOptionsHydrateController;
use Eidos\Forms\Http\Controllers\Headless\HeadlessSchemaController;
use Eidos\Forms\Http\Controllers\Headless\HeadlessSubmissionStatusController;
use Eidos\Forms\Http\Controllers\Headless\HeadlessSubmitController;
use Eidos\Forms\Http\Controllers\Headless\HeadlessValidateController;
use Eidos\Forms\Http\Controllers\Inbox\InboxController;
use Eidos\Forms\Http\Controllers\Inbox\InboxExportController;
use Eidos\Forms\Http\Controllers\Inbox\InboxSubmissionController;
use Eidos\Forms\Http\Controllers\Inbox\InboxTransitionController;
use Eidos\Forms\Http\Controllers\InvitationResendController;
use Eidos\Forms\Http\Controllers\LazyNodeController;
use Eidos\Forms\Http\Controllers\LocaleOverlayController;
use Eidos\Forms\Http\Controllers\LookupController;
use Eidos\Forms\Http\Controllers\McpController;
use Eidos\Forms\Http\Controllers\MultipartUploadController;
use Eidos\Forms\Http\Controllers\NotificationUnsubscribeController;
use Eidos\Forms\Http\Controllers\OfflineSubmissionController;
use Eidos\Forms\Http\Controllers\OptionsController;
use Eidos\Forms\Http\Controllers\OptionsHydrateController;
use Eidos\Forms\Http\Controllers\PartialSubmissionController;
use Eidos\Forms\Http\Controllers\PaymentController;
use Eidos\Forms\Http\Controllers\PaymentWebhookController;
use Eidos\Forms\Http\Controllers\PdfExportController;
use Eidos\Forms\Http\Controllers\PlaygroundController;
use Eidos\Forms\Http\Controllers\QuizController;
use Eidos\Forms\Http\Controllers\ReviewCommentController;
use Eidos\Forms\Http\Controllers\RevisionController;
use Eidos\Forms\Http\Controllers\SchemaController;
use Eidos\Forms\Http\Controllers\ServerConditionController;
use Eidos\Forms\Http\Controllers\SessionPingController;
use Eidos\Forms\Http\Controllers\SessionRecoveryController;
use Eidos\Forms\Http\Controllers\Signing\DocumentDownloadController;
use Eidos\Forms\Http\Controllers\Signing\SigningController;
use Eidos\Forms\Http\Controllers\Submissions\SubmissionCancelController;
use Eidos\Forms\Http\Controllers\Submissions\SubmissionEditController;
use Eidos\Forms\Http\Controllers\Submissions\SubmissionLookupController;
use Eidos\Forms\Http\Controllers\TelemetryController;
use Eidos\Forms\Http\Controllers\TemplateController;
use Eidos\Forms\Http\Controllers\TempUploadController;
use Eidos\Forms\Http\Controllers\TimerController;
use Eidos\Forms\Http\Controllers\TusUploadController;
use Eidos\Forms\Http\Controllers\ValidateFormController;
use Eidos\Forms\Http\Middleware\EnforceFormTimers;
use Eidos\Forms\Http\Middleware\EnsureAdminEnabled;
use Eidos\Forms\Http\Middleware\EnsureAnalyticsEnabled;
use Eidos\Forms\Http\Middleware\EnsureMcpEnabled;
use Eidos\Forms\Http\Middleware\FormRateLimiter;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Http\Middleware\VerifyBotDetection;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Http\Middleware\VerifyHeadlessRequest;
use Eidos\Forms\Http\Middleware\VerifyOfflineReplay;
use Eidos\Forms\Observability\AttachFormBuilderContext;
use Eidos\Forms\Support\DevToolsGate;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Route;

$prefix = config('form-builder.route_prefix', '_form-builder');
$resolvedPrefix = is_string($prefix) ? $prefix : '_form-builder';
$middleware = config('form-builder.middleware', ['web']);
$resolvedMiddleware = is_array($middleware) ? array_values($middleware) : ['web'];
$externalMiddleware = config('form-builder.external_middleware');
$resolvedExternalMiddleware = is_array($externalMiddleware)
    ? array_values($externalMiddleware)
    : (is_string($externalMiddleware) && trim($externalMiddleware) !== ''
        ? [trim($externalMiddleware)]
        : $resolvedMiddleware);
$aiExcludedMiddleware = config('form-builder.ai.excluded_middleware', []);
$resolvedAiExcludedMiddleware = is_array($aiExcludedMiddleware)
    ? array_values(array_filter($aiExcludedMiddleware, static fn (mixed $item): bool => is_string($item) && trim($item) !== ''))
    : [];

// Register MCP outside form-builder.middleware (web/CSRF) so stateless bearer-token clients never hit 419.
if (config('form-builder.mcp.enabled') === true) {
    $mcpMiddleware = config('form-builder.mcp.middleware', ['auth']);
    $resolvedMcpMiddleware = is_array($mcpMiddleware)
        ? array_values($mcpMiddleware)
        : (is_string($mcpMiddleware) && trim($mcpMiddleware) !== '' ? [trim($mcpMiddleware)] : ['auth']);

    Route::prefix($resolvedPrefix)
        ->name('form-builder.')
        ->group(static function () use ($resolvedMcpMiddleware): void {
            Route::post('/mcp', McpController::class)
                ->middleware([
                    EnsureMcpEnabled::class,
                    ...$resolvedMcpMiddleware,
                    FormRateLimiter::class.':mcp',
                ])
                ->name('mcp');
        });
}

// Register payment webhook outside web/CSRF so gateway signatures authenticate raw request bodies.
$webhookPath = config('form-builder.payments.webhook_path', 'webhooks/payments/{gateway}');
$resolvedWebhookPath = is_string($webhookPath) && trim($webhookPath) !== ''
    ? '/'.ltrim(trim($webhookPath), '/')
    : '/webhooks/payments/{gateway}';
$webhookMiddleware = config('form-builder.payments.webhook_middleware', []);
$resolvedWebhookMiddleware = is_array($webhookMiddleware)
    ? array_values($webhookMiddleware)
    : (is_string($webhookMiddleware) && trim($webhookMiddleware) !== '' ? [trim($webhookMiddleware)] : []);

Route::prefix($resolvedPrefix)
    ->name('form-builder.')
    ->group(static function () use ($resolvedWebhookPath, $resolvedWebhookMiddleware): void {
        Route::post($resolvedWebhookPath, PaymentWebhookController::class)
            ->middleware($resolvedWebhookMiddleware)
            ->name('payments.webhook');
    });

Route::prefix($resolvedPrefix)
    ->middleware([
        ...$resolvedExternalMiddleware,
        AttachFormBuilderContext::class.':inertia',
    ])
    ->name('form-builder.')
    ->group(static function (): void {
        Route::get('/{formKey}/resume/{token}', [GuestResumeController::class, 'confirm'])
            ->middleware([
                FormRateLimiter::class.':resume-consume',
            ])
            ->name('resume.confirm');

        Route::post('/{formKey}/resume/{token}', [GuestResumeController::class, 'consume'])
            ->middleware([
                FormRateLimiter::class.':resume-consume',
            ])
            ->name('resume.consume');

        Route::get('/{formKey}/sign/{token}', [SigningController::class, 'start'])
            ->middleware([
                FormRateLimiter::class.':signing',
            ])
            ->name('signing.start');

        Route::post('/{formKey}/sign/{token}', [SigningController::class, 'open'])
            ->middleware([
                FormRateLimiter::class.':signing',
            ])
            ->name('signing.open');

        Route::get('/{formKey}/signing/{signer}', [SigningController::class, 'show'])
            ->whereUlid('signer')
            ->middleware([
                FormRateLimiter::class.':signing',
            ])
            ->name('signing.show');

        Route::get('/{formKey}/signing/{signer}/document', [SigningController::class, 'document'])
            ->whereUlid('signer')
            ->middleware([
                FormRateLimiter::class.':signing',
            ])
            ->name('signing.document');

        Route::post('/{formKey}/signing/{signer}', [SigningController::class, 'sign'])
            ->whereUlid('signer')
            ->middleware([
                VerifyFormContextToken::class,
                FormRateLimiter::class.':signing',
            ])
            ->name('signing.sign');

        Route::post('/{formKey}/signing/{signer}/decline', [SigningController::class, 'decline'])
            ->whereUlid('signer')
            ->middleware([
                VerifyFormContextToken::class,
                FormRateLimiter::class.':signing',
            ])
            ->name('signing.decline');
    });

Route::prefix($resolvedPrefix)
    ->middleware([
        ...$resolvedMiddleware,
        AttachFormBuilderContext::class.':inertia',
    ])
    ->name('form-builder.')
    ->group(static function () use ($resolvedAiExcludedMiddleware): void {
        // Static-prefixed signed routes registered before wildcard /{formKey}/... routes.
        Route::get('/guest/{formKey}/{token}', [GuestFormController::class, 'show'])
            ->middleware([
                'signed',
                FormRateLimiter::class.':guest',
            ])
            ->name('guest.show');

        Route::get('/handoff/{formKey}/{token}', [DraftHandoffController::class, 'show'])
            ->middleware([
                'signed',
                FormRateLimiter::class.':drafts',
            ])
            ->name('handoff.show');

        Route::get('/files/{token}', DestinationFileDownloadController::class)
            ->middleware([
                'signed',
                FormRateLimiter::class.':options',
            ])
            ->name('files.download');

        // Signature verification runs unconditionally inside NotificationUnsubscribeController::verifySignedParams()
        // so invalid/expired signatures return the package's JSON 403 forbidden envelope with SECURITY_HEADERS.
        Route::get('/notifications/unsubscribe', [NotificationUnsubscribeController::class, 'show'])
            ->middleware([
                FormRateLimiter::class.':unsubscribe',
            ])
            ->name('notifications.unsubscribe.show');

        Route::post('/notifications/unsubscribe', [NotificationUnsubscribeController::class, 'store'])
            ->middleware([
                FormRateLimiter::class.':unsubscribe',
            ])
            ->name('notifications.unsubscribe.store');

        Route::post('/notifications/unsubscribe/one-click', [NotificationUnsubscribeController::class, 'oneClick'])
            ->middleware([
                FormRateLimiter::class.':unsubscribe',
            ])
            ->withoutMiddleware([ValidateCsrfToken::class])
            ->name('notifications.unsubscribe.one-click');

        Route::get('/reauth/start', [SessionRecoveryController::class, 'reauthStart'])
            ->name('reauth.start');

        Route::get('/reauth/complete', [SessionRecoveryController::class, 'reauthComplete'])
            ->middleware(['auth'])
            ->name('reauth.complete');

        Route::get('/session', SessionPingController::class)
            ->name('session.ping');

        Route::get('/oauth/{driver}/callback', [IntegrationOAuthController::class, 'callback'])
            ->middleware([
                'auth',
                FormRateLimiter::class.':oauth',
            ])
            ->name('oauth.callback');

        if (DevToolsGate::isPlaygroundEnabled(app())) {
            Route::get('/playground/manifest.json', [PlaygroundController::class, '__invoke'])
                ->defaults('format', 'json')
                ->middleware([FormRateLimiter::class.':dev'])
                ->name('playground.manifest');
        }

        Route::get('/{formKey}/schema', [SchemaController::class, 'show'])
            ->middleware([
                VerifyFormContextToken::class.':schema_load',
                RunFormMiddleware::class,
                FormRateLimiter::class.':options',
            ])
            ->name('schema');

        Route::post('/{formKey}/context/refresh', ContextRefreshController::class)
            ->middleware([
                FormRateLimiter::class.':context-refresh',
            ])
            ->name('context.refresh');

        Route::post('/{formKey}/validate', ValidateFormController::class)
            ->middleware([
                VerifyFormContextToken::class,
                EnforceFormTimers::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':validate',
            ])
            ->name('validate');

        Route::post('/{formKey}/fields/{field}/options', OptionsController::class)
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':options',
            ])
            ->name('options');

        Route::post('/{formKey}/fields/{field}/lookup', LookupController::class)
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':options',
            ])
            ->name('lookup');

        Route::get('/{formKey}/drafts', [DraftController::class, 'index'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':drafts',
            ])
            ->name('drafts.index');

        Route::post('/{formKey}/drafts', [DraftController::class, 'store'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':drafts',
                VerifyBotDetection::class.':drafts',
            ])
            ->name('drafts.store');

        Route::get('/{formKey}/drafts/{draftId}', [DraftController::class, 'show'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':drafts',
            ])
            ->name('drafts.show');

        Route::delete('/{formKey}/drafts/{draftId}', [DraftController::class, 'destroy'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':drafts',
            ])
            ->name('drafts.destroy');

        Route::post('/{formKey}/drafts/{draftId}/handoff', [DraftHandoffController::class, 'store'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':drafts',
            ])
            ->name('drafts.handoff');

        Route::post('/{formKey}/resume-links', [GuestResumeController::class, 'store'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':resume',
                VerifyBotDetection::class.':guest_resume',
            ])
            ->name('resume.store');

        Route::post('/{formKey}/resume-links/resend', [GuestResumeController::class, 'resend'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':resume',
                VerifyBotDetection::class.':guest_resume',
            ])
            ->name('resume.resend');

        Route::post('/{formKey}/conditions/evaluate', [ServerConditionController::class, 'evaluate'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':conditions',
            ])
            ->name('conditions.evaluate');

        Route::get('/{formKey}/reviews', [ReviewCommentController::class, 'index'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':reviews',
            ])
            ->name('reviews.index');

        Route::post('/{formKey}/reviews', [ReviewCommentController::class, 'store'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':reviews',
            ])
            ->name('reviews.store');

        Route::patch('/{formKey}/reviews/{commentId}', [ReviewCommentController::class, 'update'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':reviews',
            ])
            ->name('reviews.update');

        Route::post('/{formKey}/partial', [PartialSubmissionController::class, 'store'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':autosave',
            ])
            ->name('partial.store');

        Route::post('/{formKey}/autosave', [AutosaveController::class, 'store'])
            ->middleware([
                VerifyFormContextToken::class,
                EnforceFormTimers::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':autosave',
                VerifyBotDetection::class.':autosave',
            ])
            ->name('autosave.store');

        Route::delete('/{formKey}/autosave', [AutosaveController::class, 'destroy'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':autosave',
            ])
            ->name('autosave.destroy');

        Route::post('/{formKey}/uploads/temp', [TempUploadController::class, 'store'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':uploads',
                VerifyBotDetection::class.':uploads',
            ])
            ->name('uploads.store');

        Route::get('/{formKey}/uploads/temp/{token}/preview', [TempUploadController::class, 'preview'])
            ->middleware([
                'signed',
                FormRateLimiter::class.':options',
            ])
            ->name('uploads.preview');

        Route::get('/{formKey}/uploads/temp/{token}/status', [TempUploadController::class, 'status'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':upload-status',
            ])
            ->name('uploads.temp.status');

        Route::post('/{formKey}/uploads/temp/{token}/rescan', [TempUploadController::class, 'rescan'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':uploads',
            ])
            ->name('uploads.temp.rescan');

        Route::delete('/{formKey}/uploads/temp/{token}', [TempUploadController::class, 'destroy'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':uploads',
            ])
            ->name('uploads.destroy');

        // E08 Resumable tus 1.0.0 upload routes
        Route::options('/{formKey}/uploads/tus', [TusUploadController::class, 'options'])
            ->name('uploads.tus.options');

        Route::post('/{formKey}/uploads/tus', [TusUploadController::class, 'store'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':uploads',
                VerifyBotDetection::class.':uploads',
            ])
            ->name('uploads.tus.store');

        Route::match(['HEAD'], '/{formKey}/uploads/tus/{id}', [TusUploadController::class, 'head'])
            ->middleware([
                VerifyFormContextToken::class.':resumable_existing',
                RunFormMiddleware::class,
                FormRateLimiter::class.':upload-chunks',
            ])
            ->name('uploads.tus.head');

        Route::patch('/{formKey}/uploads/tus/{id}', [TusUploadController::class, 'patch'])
            ->middleware([
                VerifyFormContextToken::class.':resumable_existing',
                RunFormMiddleware::class,
                FormRateLimiter::class.':upload-chunks',
            ])
            ->name('uploads.tus.patch');

        Route::delete('/{formKey}/uploads/tus/{id}', [TusUploadController::class, 'destroy'])
            ->middleware([
                VerifyFormContextToken::class.':resumable_existing',
                RunFormMiddleware::class,
                FormRateLimiter::class.':uploads',
            ])
            ->name('uploads.tus.destroy');

        Route::get('/{formKey}/uploads/tus/{id}/result', [TusUploadController::class, 'result'])
            ->middleware([
                VerifyFormContextToken::class.':resumable_existing',
                RunFormMiddleware::class,
                FormRateLimiter::class.':upload-status',
            ])
            ->name('uploads.tus.result');

        // E08 S3 multipart presigned upload routes
        Route::post('/{formKey}/uploads/multipart', [MultipartUploadController::class, 'begin'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':uploads',
                VerifyBotDetection::class.':uploads',
            ])
            ->name('uploads.multipart.begin');

        Route::post('/{formKey}/uploads/multipart/{session}/parts', [MultipartUploadController::class, 'parts'])
            ->middleware([
                VerifyFormContextToken::class.':resumable_existing',
                RunFormMiddleware::class,
                FormRateLimiter::class.':upload-chunks',
            ])
            ->name('uploads.multipart.parts');

        Route::get('/{formKey}/uploads/multipart/{session}', [MultipartUploadController::class, 'show'])
            ->middleware([
                VerifyFormContextToken::class.':resumable_existing',
                RunFormMiddleware::class,
                FormRateLimiter::class.':upload-status',
            ])
            ->name('uploads.multipart.show');

        Route::post('/{formKey}/uploads/multipart/{session}/complete', [MultipartUploadController::class, 'complete'])
            ->middleware([
                VerifyFormContextToken::class.':resumable_existing',
                RunFormMiddleware::class,
                FormRateLimiter::class.':uploads',
            ])
            ->name('uploads.multipart.complete');

        Route::get('/{formKey}/uploads/multipart/{session}/result', [MultipartUploadController::class, 'result'])
            ->middleware([
                VerifyFormContextToken::class.':resumable_existing',
                RunFormMiddleware::class,
                FormRateLimiter::class.':upload-status',
            ])
            ->name('uploads.multipart.result');

        Route::delete('/{formKey}/uploads/multipart/{session}', [MultipartUploadController::class, 'destroy'])
            ->middleware([
                VerifyFormContextToken::class.':resumable_existing',
                RunFormMiddleware::class,
                FormRateLimiter::class.':uploads',
            ])
            ->name('uploads.multipart.destroy');

        // E07 Address lookup, Geocoding & Payments routes
        Route::post('/{formKey}/fields/{field}/address/suggest', [AddressLookupController::class, 'suggest'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':address',
                VerifyBotDetection::class.':address',
            ])
            ->name('address.suggest');

        Route::post('/{formKey}/fields/{field}/address/retrieve', [AddressLookupController::class, 'retrieve'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':address',
                VerifyBotDetection::class.':address',
            ])
            ->name('address.retrieve');

        Route::post('/{formKey}/fields/{field}/geocode', [GeocodeController::class, 'forward'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':geocode',
            ])
            ->name('geocode.forward');

        Route::post('/{formKey}/fields/{field}/reverse-geocode', [GeocodeController::class, 'reverse'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':geocode',
            ])
            ->name('geocode.reverse');

        // Signature verification runs unconditionally inside PaymentController::returnCallback()
        // so invalid/expired signatures return 403 with Referrer-Policy: no-referrer and Cache-Control: no-store.
        Route::get('/{formKey}/payments/return', [PaymentController::class, 'returnCallback'])
            ->middleware([
                FormRateLimiter::class.':payment-return',
            ])
            ->name('payments.return');

        Route::post('/{formKey}/payments/{field}/quote', [PaymentController::class, 'quote'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':payments',
                VerifyBotDetection::class.':payments',
            ])
            ->name('payments.quote');

        Route::post('/{formKey}/payments/{field}/intent', [PaymentController::class, 'intent'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':payments',
                VerifyBotDetection::class.':payments',
            ])
            ->name('payments.intent');

        // E09 Capacity, Quiz & Timer routes
        Route::get('/{formKey}/capacity', [CapacityController::class, 'index'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':capacity',
            ])
            ->name('capacity.index');

        Route::post('/{formKey}/capacity/holds', [CapacityController::class, 'storeHold'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':capacity',
                VerifyBotDetection::class.':capacity_hold',
            ])
            ->name('capacity.holds.store');

        Route::delete('/{formKey}/capacity/holds/{holdToken}', [CapacityController::class, 'destroyHold'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':capacity',
            ])
            ->name('capacity.holds.destroy');

        Route::post('/{formKey}/quiz/attempts', [QuizController::class, 'storeAttempt'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':quiz',
                VerifyBotDetection::class.':quiz_attempt',
            ])
            ->name('quiz.attempts.store');

        Route::post('/{formKey}/quiz/check', [QuizController::class, 'check'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':quiz',
            ])
            ->name('quiz.check');

        // Authenticates via X-Form-Context-Token owner OR signed URL OR Gate::allows('form-builder.viewQuizResults').
        Route::get('/{formKey}/quiz/attempts/{attemptId}/result', [QuizController::class, 'result'])
            ->middleware([
                FormRateLimiter::class.':quiz',
            ])
            ->name('quiz.attempts.result');

        Route::get('/{formKey}/timer', [TimerController::class, 'index'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':timer',
            ])
            ->name('timer.index');

        Route::post('/{formKey}/timer/start', [TimerController::class, 'start'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':timer',
            ])
            ->name('timer.start');

        Route::post('/{formKey}/timer/pause', [TimerController::class, 'pause'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':timer',
            ])
            ->name('timer.pause');

        Route::post('/{formKey}/timer/resume', [TimerController::class, 'resume'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':timer',
            ])
            ->name('timer.resume');

        Route::post('/{formKey}/timer/extend', [TimerController::class, 'extend'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':timer',
            ])
            ->name('timer.extend');

        Route::post('/{formKey}/timer/commit-step', [TimerController::class, 'commitStep'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':timer',
            ])
            ->name('timer.commit-step');

        Route::get('/{formKey}/templates', [TemplateController::class, 'index'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':templates',
            ])
            ->name('templates.index');

        Route::post('/{formKey}/templates', [TemplateController::class, 'store'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':templates',
            ])
            ->name('templates.store');

        Route::get('/{formKey}/templates/{templateId}', [TemplateController::class, 'show'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':templates',
            ])
            ->name('templates.show');

        Route::delete('/{formKey}/templates/{templateId}', [TemplateController::class, 'destroy'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':templates',
            ])
            ->name('templates.destroy');

        Route::get('/{formKey}/revisions', [RevisionController::class, 'index'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':revisions',
            ])
            ->name('revisions.index');

        Route::get('/{formKey}/revisions/{revisionId}', [RevisionController::class, 'show'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':revisions',
            ])
            ->name('revisions.show');

        // Wave 4F: Submission lookup MUST be registered before whereUlid('submission') routes.
        Route::get('/{formKey}/submissions/lookup', [SubmissionLookupController::class, 'create'])
            ->middleware([
                RunFormMiddleware::class.':optional_context',
                FormRateLimiter::class.':submission-lookup',
            ])
            ->name('submissions.lookup.create');

        Route::post('/{formKey}/submissions/lookup', [SubmissionLookupController::class, 'store'])
            ->middleware([
                RunFormMiddleware::class.':optional_context',
                FormRateLimiter::class.':submission-lookup',
                VerifyBotDetection::class.':submission_lookup',
            ])
            ->name('submissions.lookup.store');

        Route::get('/{formKey}/submissions/{submission}', [SubmissionEditController::class, 'view'])
            ->whereUlid('submission')
            ->middleware([
                FormRateLimiter::class.':submission-edit',
            ])
            ->name('submissions.view');

        Route::get('/{formKey}/submissions/{submission}/edit', [SubmissionEditController::class, 'edit'])
            ->whereUlid('submission')
            ->middleware([
                FormRateLimiter::class.':submission-edit',
            ])
            ->name('submissions.edit');

        Route::put('/{formKey}/submissions/{submission}', [SubmissionEditController::class, 'update'])
            ->whereUlid('submission')
            ->middleware([
                VerifyFormContextToken::class,
                FormRateLimiter::class.':submission-edit',
            ])
            ->name('submissions.update');

        Route::post('/{formKey}/submissions/{submission}/withdraw', [SubmissionEditController::class, 'withdraw'])
            ->whereUlid('submission')
            ->middleware([
                VerifyFormContextToken::class,
                FormRateLimiter::class.':transitions',
            ])
            ->name('submissions.withdraw');

        Route::post('/{formKey}/submissions/{submission}/cancel', SubmissionCancelController::class)
            ->whereUlid('submission')
            ->middleware([
                VerifyFormContextToken::class,
                FormRateLimiter::class.':undo',
            ])
            ->name('submissions.cancel');

        Route::get('/{formKey}/submissions/{submissionId}/status', DeferredSubmissionStatusController::class)
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':options',
            ])
            ->name('submissions.status');

        Route::post('/{formKey}/pdf', PdfExportController::class)
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':pdf',
            ])
            ->name('pdf');

        Route::post('/{formKey}/telemetry', TelemetryController::class)
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':telemetry',
            ])
            ->name('telemetry');

        // Wave 4F: Opt-in CSRF-exempt beacon alias delegating to canonical TelemetryController.
        Route::post('/{formKey}/analytics/events', TelemetryController::class)
            ->middleware([
                EnsureAnalyticsEnabled::class,
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':analytics',
            ])
            ->withoutMiddleware([ValidateCsrfToken::class])
            ->name('analytics.events');

        // Wave 4F: E02 Documents & E-Signing
        Route::get('/{formKey}/documents/{document}/download', DocumentDownloadController::class)
            ->whereUlid('document')
            ->middleware([
                'signed',
                FormRateLimiter::class.':documents',
            ])
            ->name('documents.download');

        // Wave 4F: E03 Offline Submission Replay
        Route::post('/{formKey}/offline-submissions', OfflineSubmissionController::class)
            ->middleware([
                VerifyOfflineReplay::class,
                FormRateLimiter::class.':offline',
            ])
            ->name('offline.store');

        // Wave 4F: E11 UX Patterns, Reach & Localization
        Route::get('/{formKey}/print/blank', [BlankPrintController::class, 'show'])
            ->middleware([
                FormRateLimiter::class.':print',
            ])
            ->name('print.blank');

        Route::get('/{formKey}/i18n/{locale}', [LocaleOverlayController::class, 'show'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':i18n',
            ])
            ->name('i18n.overlay');

        Route::post('/{formKey}/conflict', [ConflictController::class, 'diff'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class.':allow_missing_subject',
                FormRateLimiter::class.':conflicts',
            ])
            ->name('conflict');

        // Filter presets: register /default BEFORE /{preset}.
        Route::get('/{formKey}/filter-presets', [FilterPresetController::class, 'index'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':filter-presets',
            ])
            ->name('filter-presets.index');

        Route::post('/{formKey}/filter-presets', [FilterPresetController::class, 'store'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':filter-presets',
            ])
            ->name('filter-presets.store');

        Route::put('/{formKey}/filter-presets/default', [FilterPresetController::class, 'setDefault'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':filter-presets',
            ])
            ->name('filter-presets.default');

        Route::patch('/{formKey}/filter-presets/{preset}', [FilterPresetController::class, 'update'])
            ->whereUlid('preset')
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':filter-presets',
            ])
            ->name('filter-presets.update');

        Route::delete('/{formKey}/filter-presets/{preset}', [FilterPresetController::class, 'destroy'])
            ->whereUlid('preset')
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':filter-presets',
            ])
            ->name('filter-presets.destroy');

        Route::get('/{formKey}/nodes/{nodeKey}', [LazyNodeController::class, 'show'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':nodes',
            ])
            ->name('nodes.show');

        // Wave 4F: E12 Batching & Opt-in Public GET Options
        Route::post('/{formKey}/options/hydrate', OptionsHydrateController::class)
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':hydrate',
            ])
            ->name('options.hydrate');

        Route::get('/{formKey}/fields/{field}/options', [OptionsHydrateController::class, 'getPublicOptions'])
            ->middleware([
                FormRateLimiter::class.':options',
            ])
            ->name('options.public');

        // Wave 4F: E13 AI Classification
        $classifyRoute = Route::post('/{formKey}/fields/{field}/ai/classify', ClassifyController::class)
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':ai',
            ])
            ->name('ai.classify');
        if ($resolvedAiExcludedMiddleware !== []) {
            $classifyRoute->withoutMiddleware($resolvedAiExcludedMiddleware);
        }

        Route::post('/{formKey}/bot/verify', BotVerificationController::class)
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':bot-verify',
            ])
            ->name('bot.verify');

        Route::post('/{formKey}/access/unlock', AccessUnlockController::class)
            ->middleware([
                VerifyFormContextToken::class.':allow_locked',
                RunFormMiddleware::class,
                FormRateLimiter::class.':access-unlock',
            ])
            ->name('access.unlock');

        Route::post('/{formKey}/invitations/resend', InvitationResendController::class)
            ->middleware([
                VerifyFormContextToken::class.':allow_locked',
                RunFormMiddleware::class,
                FormRateLimiter::class.':invitation-resend',
                VerifyBotDetection::class.':invitation_resend',
            ])
            ->name('invitations.resend');

        Route::post('/{formKey}/fields/{field}/verification/send', [FieldVerificationController::class, 'send'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':verification-send',
                VerifyBotDetection::class.':otp_send',
            ])
            ->name('fields.verification.send');

        Route::post('/{formKey}/fields/{field}/verification/confirm', [FieldVerificationController::class, 'confirm'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':verification-confirm',
            ])
            ->name('fields.verification.confirm');

        Route::get('/{formKey}/session/csrf', [SessionRecoveryController::class, 'csrf'])
            ->middleware([
                VerifyFormContextToken::class.':refresh',
                FormRateLimiter::class.':context-refresh',
            ])
            ->name('session.csrf');

        Route::post('/{formKey}/session/keepalive', [SessionRecoveryController::class, 'keepalive'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':session-keepalive',
            ])
            ->name('session.keepalive');

        Route::post('/{formKey}/fields/{field}/reveal', [FieldRevealController::class, 'reveal'])
            ->middleware([
                VerifyFormContextToken::class,
                RunFormMiddleware::class,
                FormRateLimiter::class.':reveal',
            ])
            ->name('fields.reveal');

        Route::get('/{formKey}/fields/{field}/reveal-file', [FieldRevealController::class, 'revealFile'])
            ->middleware([
                'signed',
                'auth',
                FormRateLimiter::class.':reveal',
            ])
            ->name('fields.reveal-file');

        if (DevToolsGate::isPlaygroundEnabled(app())) {
            Route::get('/playground', PlaygroundController::class)
                ->name('playground');
        }

        if (DevToolsGate::isInspectorEnabled(app())) {
            Route::post('/{formKey}/dev/fake-data', [PlaygroundController::class, 'fakeData'])
                ->middleware([
                    VerifyFormContextToken::class,
                    RunFormMiddleware::class,
                    FormRateLimiter::class.':options',
                ])
                ->name('dev.fake-data');

            Route::post('/{formKey}/dev/preview-as', [PreviewAsController::class, 'preview'])
                ->middleware([
                    VerifyFormContextToken::class,
                    RunFormMiddleware::class,
                    FormRateLimiter::class.':dev',
                ])
                ->name('dev.preview-as');

            Route::get('/{formKey}/dev/preview-as/subjects', [PreviewAsController::class, 'subjects'])
                ->middleware([
                    VerifyFormContextToken::class,
                    RunFormMiddleware::class,
                    FormRateLimiter::class.':dev',
                ])
                ->name('dev.preview-as.subjects');
        }
    });

// Admin privacy routes are opt-in and never use VerifyFormContextToken.
if (config('form-builder.admin.enabled') === true) {
    $adminPrefix = config('form-builder.admin.prefix', 'form-builder/admin');
    $resolvedAdminPrefix = is_string($adminPrefix) && trim($adminPrefix) !== ''
        ? trim($adminPrefix, '/')
        : 'form-builder/admin';
    $adminMiddleware = config('form-builder.admin.middleware', ['web', 'auth']);
    $resolvedAdminMiddleware = is_array($adminMiddleware)
        ? array_values($adminMiddleware)
        : (is_string($adminMiddleware) && trim($adminMiddleware) !== '' ? [trim($adminMiddleware)] : ['web', 'auth']);

    Route::prefix($resolvedAdminPrefix)
        ->middleware([
            ...$resolvedAdminMiddleware,
            EnsureAdminEnabled::class,
            AttachFormBuilderContext::class.':inertia',
            FormRateLimiter::class.':admin',
        ])
        ->name('form-builder.admin.')
        ->group(static function (): void {
            Route::prefix('privacy')
                ->middleware([FormRateLimiter::class.':privacy-admin'])
                ->name('privacy.')
                ->group(static function (): void {
                    Route::get('/retention/runs', [PrivacyRetentionController::class, 'index'])
                        ->name('retention.runs.index');
                    Route::get('/retention/runs/{run}', [PrivacyRetentionController::class, 'show'])
                        ->name('retention.runs.show');
                    Route::post('/retention/preview', [PrivacyRetentionController::class, 'preview'])
                        ->name('retention.preview');
                    Route::post('/retention/execute', [PrivacyRetentionController::class, 'execute'])
                        ->name('retention.execute');

                    Route::get('/holds', [PrivacyHoldController::class, 'index'])
                        ->name('holds.index');
                    Route::post('/holds', [PrivacyHoldController::class, 'store'])
                        ->name('holds.store');
                    Route::post('/holds/{hold}/release', [PrivacyHoldController::class, 'release'])
                        ->name('holds.release');

                    Route::get('/requests', [PrivacyDsrController::class, 'index'])
                        ->name('requests.index');
                    Route::post('/requests', [PrivacyDsrController::class, 'store'])
                        ->name('requests.store');
                    Route::get('/requests/{id}', [PrivacyDsrController::class, 'show'])
                        ->name('requests.show');
                    Route::post('/requests/{id}/verify', [PrivacyDsrController::class, 'verify'])
                        ->name('requests.verify');
                    Route::post('/requests/{id}/dry-run', [PrivacyDsrController::class, 'dryRun'])
                        ->name('requests.dry-run');
                    Route::post('/requests/{id}/execute', [PrivacyDsrController::class, 'execute'])
                        ->name('requests.execute');
                    Route::post('/requests/{id}/export', [PrivacyDsrController::class, 'export'])
                        ->name('requests.export');
                    Route::post('/requests/{id}/reject', [PrivacyDsrController::class, 'reject'])
                        ->name('requests.reject');
                    Route::post('/requests/{id}/cancel', [PrivacyDsrController::class, 'cancel'])
                        ->name('requests.cancel');
                    Route::get('/requests/{id}/download', [PrivacyDsrController::class, 'download'])
                        ->middleware(['signed'])
                        ->name('requests.download');

                    Route::get('/access-logs', [PrivacyAccessLogController::class, 'index'])
                        ->name('access-logs.index');
                });

            Route::prefix('integrations')
                ->middleware([FormRateLimiter::class.':integrations-admin'])
                ->name('integrations.')
                ->group(static function (): void {
                    Route::get('/deliveries', [IntegrationDeliveryController::class, 'index'])
                        ->name('deliveries.index');
                    Route::get('/deliveries/{delivery}', [IntegrationDeliveryController::class, 'show'])
                        ->name('deliveries.show');
                    Route::post('/deliveries/{delivery}/replay', [IntegrationDeliveryController::class, 'replay'])
                        ->name('deliveries.replay');
                    Route::post('/deliveries/{delivery}/cancel', [IntegrationDeliveryController::class, 'cancel'])
                        ->name('deliveries.cancel');

                    Route::get('/endpoints', [IntegrationEndpointController::class, 'index'])
                        ->name('endpoints.index');
                    Route::get('/endpoints/{endpoint}', [IntegrationEndpointController::class, 'show'])
                        ->name('endpoints.show');
                    Route::post('/endpoints/{endpoint}/replay', [IntegrationEndpointController::class, 'replay'])
                        ->name('endpoints.replay');
                    Route::post('/endpoints/{endpoint}/test', [IntegrationEndpointController::class, 'test'])
                        ->name('endpoints.test');
                    Route::post('/endpoints/{endpoint}/enable', [IntegrationEndpointController::class, 'enable'])
                        ->name('endpoints.enable');
                    Route::post('/endpoints/{endpoint}/disable', [IntegrationEndpointController::class, 'disable'])
                        ->name('endpoints.disable');
                    Route::post('/endpoints/{endpoint}/rotate-secret', [IntegrationEndpointController::class, 'rotateSecret'])
                        ->name('endpoints.rotate-secret');
                    Route::post('/endpoints/{endpoint}/preview', [IntegrationEndpointController::class, 'preview'])
                        ->name('endpoints.preview');

                    Route::get('/connections', [IntegrationConnectionController::class, 'index'])
                        ->name('connections.index');
                    Route::post('/connections/{driver}/authorize', [IntegrationOAuthController::class, 'authorize'])
                        ->middleware([FormRateLimiter::class.':oauth'])
                        ->name('connections.authorize');
                    Route::post('/connections/{connection}/revoke', [IntegrationConnectionController::class, 'revoke'])
                        ->name('connections.revoke');
                });

            Route::prefix('inbox')
                ->name('inbox.')
                ->group(static function (): void {
                    Route::get('/', [InboxController::class, 'forms'])
                        ->middleware([FormRateLimiter::class.':inbox'])
                        ->name('forms');
                    Route::get('/{formKey}', [InboxController::class, 'index'])
                        ->middleware([FormRateLimiter::class.':inbox'])
                        ->name('index');
                    Route::get('/{formKey}/submissions/{submission}', [InboxSubmissionController::class, 'show'])
                        ->whereUlid('submission')
                        ->middleware([FormRateLimiter::class.':inbox'])
                        ->name('submissions.show');
                    Route::post('/{formKey}/submissions/{submission}/transitions', [InboxTransitionController::class, 'store'])
                        ->whereUlid('submission')
                        ->middleware([FormRateLimiter::class.':transitions'])
                        ->name('submissions.transitions');
                    Route::post('/{formKey}/submissions/{submission}/edit-link', [InboxSubmissionController::class, 'editLink'])
                        ->whereUlid('submission')
                        ->middleware([FormRateLimiter::class.':transitions'])
                        ->name('submissions.edit-link');
                    Route::delete('/{formKey}/submissions/{submission}', [InboxSubmissionController::class, 'destroy'])
                        ->whereUlid('submission')
                        ->middleware([FormRateLimiter::class.':transitions'])
                        ->name('submissions.destroy');
                    Route::post('/{formKey}/exports', [InboxExportController::class, 'store'])
                        ->middleware([FormRateLimiter::class.':export'])
                        ->name('exports.store');
                    Route::get('/{formKey}/exports/{export}', [InboxExportController::class, 'show'])
                        ->whereUlid('export')
                        ->middleware([FormRateLimiter::class.':inbox'])
                        ->name('exports.show');
                    Route::get('/{formKey}/exports/{export}/download', [InboxExportController::class, 'download'])
                        ->whereUlid('export')
                        ->middleware(['signed', FormRateLimiter::class.':export'])
                        ->name('exports.download');
                    Route::get('/{formKey}/submissions/{submission}/notifications', [SubmissionNotificationController::class, 'index'])
                        ->name('submissions.notifications.index');
                    Route::post('/{formKey}/submissions/{submission}/notifications/{log}/resend', [SubmissionNotificationController::class, 'resend'])
                        ->name('submissions.notifications.resend');
                });

            // E02 Documents & E-Signing admin endpoints (named form-builder.admin.documents.* / envelopes.*).
            Route::get('/inbox/{formKey}/submissions/{submission}/documents/{document}', [SubmissionDocumentController::class, 'download'])
                ->whereUlid('submission')
                ->whereUlid('document')
                ->middleware([FormRateLimiter::class.':documents'])
                ->name('documents.download');
            Route::post('/inbox/{formKey}/submissions/{submission}/documents/{templateKey}/regenerate', [SubmissionDocumentController::class, 'regenerate'])
                ->whereUlid('submission')
                ->middleware([FormRateLimiter::class.':documents'])
                ->name('documents.regenerate');
            Route::get('/inbox/{formKey}/submissions/{submission}/envelopes', [SubmissionEnvelopeController::class, 'index'])
                ->whereUlid('submission')
                ->middleware([FormRateLimiter::class.':signing'])
                ->name('envelopes.index');
            Route::post('/inbox/{formKey}/submissions/{submission}/envelopes/{envelope}/void', [SubmissionEnvelopeController::class, 'void'])
                ->whereUlid('submission')
                ->whereUlid('envelope')
                ->middleware([FormRateLimiter::class.':signing'])
                ->name('envelopes.void');
            Route::post('/inbox/{formKey}/submissions/{submission}/envelopes/{envelope}/signers/{signer}/resend', [SubmissionEnvelopeController::class, 'resend'])
                ->whereUlid('submission')
                ->whereUlid('envelope')
                ->whereUlid('signer')
                ->middleware([FormRateLimiter::class.':signing'])
                ->name('envelopes.signers.resend');
            Route::post('/inbox/{formKey}/submissions/{submission}/envelopes/{envelope}/signers/{signer}/reassign', [SubmissionEnvelopeController::class, 'reassign'])
                ->whereUlid('submission')
                ->whereUlid('envelope')
                ->whereUlid('signer')
                ->middleware([FormRateLimiter::class.':signing'])
                ->name('envelopes.signers.reassign');
            Route::get('/inbox/{formKey}/submissions/{submission}/envelopes/{envelope}/certificate', [SubmissionEnvelopeController::class, 'certificate'])
                ->whereUlid('submission')
                ->whereUlid('envelope')
                ->middleware([FormRateLimiter::class.':signing'])
                ->name('envelopes.certificate');

            // E12 Analytics & Experiments admin endpoints.
            Route::prefix('analytics')
                ->middleware([FormRateLimiter::class.':analytics'])
                ->name('analytics.')
                ->group(static function (): void {
                    Route::get('/{formKey}', [AnalyticsController::class, 'show'])
                        ->name('show');
                    Route::get('/{formKey}/export.csv', [AnalyticsController::class, 'exportCsv'])
                        ->name('export');
                    Route::get('/{formKey}/experiments/{key}', [AnalyticsController::class, 'experiment'])
                        ->name('experiments.show');
                });
        });
}

// Wave 4F: Stateless Embed routes (no web/CSRF middleware).
if (config('form-builder.embed.enabled') === true) {
    Route::prefix($resolvedPrefix)
        ->middleware([AttachFormBuilderContext::class.':embed'])
        ->name('form-builder.embed.')
        ->group(static function (): void {
            Route::get('/{formKey}/embed', [EmbedController::class, 'document'])
                ->middleware([FormRateLimiter::class.':embed'])
                ->name('document');
            Route::post('/{formKey}/embed/session', [EmbedController::class, 'session'])
                ->middleware([FormRateLimiter::class.':embed'])
                ->name('session');
            Route::options('/{formKey}/embed/session', [EmbedController::class, 'preflight'])
                ->middleware([FormRateLimiter::class.':embed'])
                ->name('preflight');
        });
}

// Wave 4F: Stateless Headless JSON API routes (no web/CSRF middleware).
if (config('form-builder.headless.enabled') === true) {
    $headlessPrefix = config('form-builder.headless.prefix', 'api/_form-builder/v1');
    $resolvedHeadlessPrefix = is_string($headlessPrefix) && trim($headlessPrefix) !== ''
        ? trim($headlessPrefix, '/')
        : 'api/_form-builder/v1';
    $headlessMiddleware = config('form-builder.headless.middleware', ['api']);
    $resolvedHeadlessMiddleware = is_array($headlessMiddleware)
        ? array_values($headlessMiddleware)
        : (is_string($headlessMiddleware) && trim($headlessMiddleware) !== '' ? [trim($headlessMiddleware)] : ['api']);

    Route::prefix($resolvedHeadlessPrefix)
        ->middleware($resolvedHeadlessMiddleware)
        ->name('form-builder.headless.')
        ->group(static function (): void {
            Route::get('/forms', [HeadlessFormsController::class, 'index'])
                ->middleware([FormRateLimiter::class.':headless-schema'])
                ->name('forms.index');
            Route::get('/{formKey}/schema', [HeadlessSchemaController::class, 'show'])
                ->middleware([FormRateLimiter::class.':headless-schema'])
                ->name('schema');
            Route::post('/{formKey}/validate', HeadlessValidateController::class)
                ->middleware([FormRateLimiter::class.':headless-validate'])
                ->name('validate');
            Route::post('/{formKey}/submit', HeadlessSubmitController::class)
                ->middleware([FormRateLimiter::class.':headless-submit'])
                ->name('submit');
            Route::get('/{formKey}/submissions/{submissionId}/status', HeadlessSubmissionStatusController::class)
                ->middleware([FormRateLimiter::class.':headless-schema'])
                ->name('submissions.status');
            Route::post('/{formKey}/fields/{field}/options', HeadlessOptionsController::class)
                ->middleware([FormRateLimiter::class.':options'])
                ->name('options');
            Route::post('/{formKey}/options/hydrate', HeadlessOptionsHydrateController::class)
                ->middleware([FormRateLimiter::class.':hydrate'])
                ->name('options.hydrate');
            Route::post('/{formKey}/fields/{field}/lookup', HeadlessLookupController::class)
                ->middleware([FormRateLimiter::class.':options'])
                ->name('lookup');
            Route::post('/{formKey}/uploads/temp', [TempUploadController::class, 'store'])
                ->middleware([VerifyHeadlessRequest::class.':uploads', VerifyFormContextToken::class, RunFormMiddleware::class, FormRateLimiter::class.':uploads', VerifyBotDetection::class.':uploads'])
                ->name('uploads.store');
            Route::delete('/{formKey}/uploads/temp/{token}', [TempUploadController::class, 'destroy'])
                ->middleware([VerifyHeadlessRequest::class, VerifyFormContextToken::class, RunFormMiddleware::class, FormRateLimiter::class.':uploads'])
                ->name('uploads.destroy');
            Route::get('/{formKey}/drafts', [DraftController::class, 'index'])
                ->middleware([VerifyHeadlessRequest::class, VerifyFormContextToken::class, RunFormMiddleware::class, FormRateLimiter::class.':drafts'])
                ->name('drafts.index');
            Route::post('/{formKey}/drafts', [DraftController::class, 'store'])
                ->middleware([VerifyHeadlessRequest::class, VerifyFormContextToken::class, RunFormMiddleware::class, FormRateLimiter::class.':drafts', VerifyBotDetection::class.':drafts'])
                ->name('drafts.store');
            Route::delete('/{formKey}/drafts/{draftId}', [DraftController::class, 'destroy'])
                ->middleware([VerifyHeadlessRequest::class, VerifyFormContextToken::class, RunFormMiddleware::class, FormRateLimiter::class.':drafts'])
                ->name('drafts.destroy');
            Route::get('/{formKey}/i18n/{locale}', [LocaleOverlayController::class, 'show'])
                ->middleware([VerifyHeadlessRequest::class, VerifyFormContextToken::class, RunFormMiddleware::class, FormRateLimiter::class.':i18n'])
                ->name('i18n.overlay');
            Route::post('/{formKey}/context/refresh', ContextRefreshController::class)
                ->middleware([VerifyHeadlessRequest::class.':refresh', FormRateLimiter::class.':context-refresh'])
                ->name('context.refresh');
        });
}
