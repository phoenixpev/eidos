<?php

declare(strict_types=1);

use Eidos\Forms\Http\Controllers\AutosaveController;
use Eidos\Forms\Http\Controllers\ContextRefreshController;
use Eidos\Forms\Http\Controllers\DeferredSubmissionStatusController;
use Eidos\Forms\Http\Controllers\DraftController;
use Eidos\Forms\Http\Controllers\DraftHandoffController;
use Eidos\Forms\Http\Controllers\GuestFormController;
use Eidos\Forms\Http\Controllers\LookupController;
use Eidos\Forms\Http\Controllers\McpController;
use Eidos\Forms\Http\Controllers\OptionsController;
use Eidos\Forms\Http\Controllers\PartialSubmissionController;
use Eidos\Forms\Http\Controllers\PdfExportController;
use Eidos\Forms\Http\Controllers\PlaygroundController;
use Eidos\Forms\Http\Controllers\ReviewCommentController;
use Eidos\Forms\Http\Controllers\RevisionController;
use Eidos\Forms\Http\Controllers\SchemaController;
use Eidos\Forms\Http\Controllers\TelemetryController;
use Eidos\Forms\Http\Controllers\TemplateController;
use Eidos\Forms\Http\Controllers\TempUploadController;
use Eidos\Forms\Http\Controllers\ValidateFormController;
use Eidos\Forms\Http\Middleware\EnsureMcpEnabled;
use Eidos\Forms\Http\Middleware\FormRateLimiter;
use Eidos\Forms\Http\Middleware\RunFormMiddleware;
use Eidos\Forms\Http\Middleware\VerifyFormContextToken;
use Eidos\Forms\Support\DevToolsGate;
use Illuminate\Support\Facades\Route;

$prefix = config('form-builder.route_prefix', '_form-builder');
$resolvedPrefix = is_string($prefix) ? $prefix : '_form-builder';
$middleware = config('form-builder.middleware', ['web']);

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

Route::prefix($resolvedPrefix)
    ->middleware(is_array($middleware) ? $middleware : ['web'])
    ->name('form-builder.')
    ->group(static function (): void {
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
                RunFormMiddleware::class,
                FormRateLimiter::class.':autosave',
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
        }
    });
