<?php

declare(strict_types=1);

namespace Eidos\Forms\Forms;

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
        $result = $form->validateRequest($request);

        $headers = [
            'Precognition' => 'true',
            'Vary' => 'Precognition',
        ];

        $rawBag = $request->header('X-Inertia-Error-Bag');
        if (is_string($rawBag) && preg_match('/^[a-zA-Z0-9_-]{1,120}$/', $rawBag) === 1) {
            $headers['X-Inertia-Error-Bag'] = $rawBag;
        }

        if ($result['valid']) {
            $headers['Precognition-Success'] = 'true';

            return new Response('', 204, $headers);
        }

        $firstError = 'The given data was invalid.';
        foreach ($result['errors'] as $messages) {
            if ($messages !== []) {
                $firstError = $messages[0];
                break;
            }
        }

        return new JsonResponse([
            'message' => $firstError,
            'errors' => $result['errors'],
        ], 422, $headers);
    }
}
