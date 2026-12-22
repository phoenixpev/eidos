<?php

declare(strict_types=1);

namespace Eidos\Forms\Exceptions;

use Eidos\Forms\Support\PrecognitionResponse;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

final class FormValidationException extends ValidationException
{
    /** @var array<string, list<string>> */
    public array $warnings = [];

    /** @var list<string> */
    public array $requiredWarnings = [];

    public bool $warningsRequireAcknowledgement = false;

    /** @var array<string, string> */
    public array $positive = [];

    /** @var array<string, string> */
    public array $info = [];

    /** @var array<string, list<array{message: string, action: array{label: string, url: string|null, method: string, event: string|null, external: bool}|null}>> */
    public array $actionableErrors = [];

    /** @var array<string, list<array{message: string, action: array<string, mixed>}>> */
    public array $warningActions = [];

    /**
     * @param  array<string, list<string>>  $errors
     * @param  array<string, list<string>>  $warnings
     * @param  list<string>  $requiredWarnings
     * @param  array<string, string>  $positive
     * @param  array<string, string>  $info
     * @param  array<string, list<array{message: string, action: array{label: string, url: string|null, method: string, event: string|null, external: bool}|null}>>  $actionableErrors
     * @param  array<string, list<array{message: string, action: array<string, mixed>}>>  $warningActions
     */
    public static function fromFeedback(
        array $errors,
        string $errorBag,
        array $warnings = [],
        array $requiredWarnings = [],
        bool $warningsRequireAcknowledgement = false,
        array $positive = [],
        array $info = [],
        array $actionableErrors = [],
        bool $asJsonResponse = false,
        ?string $formId = null,
        array $warningActions = [],
    ): self {
        $exception = self::withMessages($errors);
        $exception->errorBag($errorBag);
        $exception->warnings = $warnings;
        $exception->requiredWarnings = $requiredWarnings;
        $exception->warningsRequireAcknowledgement = $warningsRequireAcknowledgement;
        $exception->positive = $positive;
        $exception->info = $info;
        $exception->actionableErrors = $actionableErrors;
        $exception->warningActions = $warningActions;

        if ($asJsonResponse) {
            $body = [
                'message' => PrecognitionResponse::summarizeErrors($errors),
                'errors' => $errors === [] ? new \stdClass : $errors,
                'warnings' => $exception->warnings === [] ? new \stdClass : $exception->warnings,
                'requiredWarnings' => $exception->requiredWarnings,
                'warningsRequireAcknowledgement' => $exception->warningsRequireAcknowledgement,
                'positive' => $exception->positive === [] ? new \stdClass : $exception->positive,
                'info' => $exception->info === [] ? new \stdClass : $exception->info,
                'actionableErrors' => $exception->actionableErrors === [] ? new \stdClass : $exception->actionableErrors,
            ];
            if ($exception->warningActions !== []) {
                $body['warningActions'] = $exception->warningActions;
            }
            $exception->response = new JsonResponse($body, 422);

            return $exception;
        }

        if ($exception->hasFeedback()) {
            $flashPayload = [];

            if ($exception->warnings !== []) {
                $flashPayload['warnings'] = $exception->warnings;
            }

            if ($exception->requiredWarnings !== []) {
                $flashPayload['requiredWarnings'] = $exception->requiredWarnings;
            }

            $flashPayload['warningsRequireAcknowledgement'] = $exception->warningsRequireAcknowledgement;

            if ($exception->positive !== []) {
                $flashPayload['positive'] = $exception->positive;
            }

            if ($exception->info !== []) {
                $flashPayload['info'] = $exception->info;
            }

            if ($exception->actionableErrors !== []) {
                $flashPayload['actionableErrors'] = $exception->actionableErrors;
            }

            if ($exception->warningActions !== []) {
                $flashPayload['warningActions'] = $exception->warningActions;
            }

            if ($formId !== null && $formId !== '') {
                $flashPayload['formId'] = $formId;
            }

            self::flashFeedback($flashPayload);
        }

        return $exception;
    }

    private function hasFeedback(): bool
    {
        return $this->warnings !== []
            || $this->requiredWarnings !== []
            || $this->warningsRequireAcknowledgement
            || $this->positive !== []
            || $this->info !== []
            || $this->actionableErrors !== []
            || $this->warningActions !== [];
    }

    /**
     * @param  array<string, mixed>  $flashPayload
     */
    private static function flashFeedback(array $flashPayload): void
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('request')) {
            return;
        }

        $request = $container->make('request');
        if (! $request->hasSession()) {
            return;
        }

        $session = $request->session();
        $session->flash('formBuilder', $flashPayload);

        $inertiaFlash = $session->get('inertia.flash_data', []);
        if (! is_array($inertiaFlash)) {
            $inertiaFlash = [];
        }

        $inertiaFlash['formBuilder'] = $flashPayload;
        $session->flash('inertia.flash_data', $inertiaFlash);
    }
}
