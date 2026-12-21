<?php

declare(strict_types=1);

namespace Eidos\Forms\Forms;

use Eidos\Forms\Support\PrecognitionResponse;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Optional reusable trait for host controllers using `HandlePrecognitiveRequests`
 * on form submission URLs.
 */
trait HandlesFormSubmission
{
    protected function handleFormSubmission(
        AbstractForm $form,
        Request $request,
        ?Model $record = null,
    ): mixed {
        if ($record !== null) {
            $form->forRecord($record);
        }

        if ($request->header('Precognition') === 'true') {
            return $this->precognitionResponse($form, $request);
        }

        return $form->submit($request);
    }

    private function precognitionResponse(AbstractForm $form, Request $request): Response|JsonResponse
    {
        return PrecognitionResponse::make($request, $form->validateRequest($request), formId: $form->id());
    }
}
