<?php

declare(strict_types=1);

namespace Eidos\Forms\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class FormBuilderException extends \RuntimeException
{
    public const ERROR_CODE = 'form_builder_error';

    public const STATUS_CODE = 500;

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        string $message = '',
        public readonly string $errorCode = self::ERROR_CODE,
        public readonly int $statusCode = self::STATUS_CODE,
        public readonly array $context = [],
        ?\Throwable $previous = null,
        public readonly array $details = [],
    ) {
        parent::__construct($message, $statusCode, $previous);
    }

    /**
     * @return array<string, mixed>
     */
    public function context(): array
    {
        return $this->context;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $payload = [
            'error' => $this->errorCode,
            'code' => $this->errorCode,
            'message' => $this->getMessage(),
        ];

        if ($this->details !== []) {
            $payload['details'] = $this->details;
        }

        return $payload;
    }

    public function render(Request $request): Response|false
    {
        if ($request->expectsJson()) {
            return new JsonResponse($this->toArray(), $this->statusCode);
        }

        return false;
    }
}
