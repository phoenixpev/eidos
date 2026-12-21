<?php

declare(strict_types=1);

namespace Eidos\Forms\Mcp;

use Eidos\Forms\Exceptions\FormBuilderException;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use JsonException;
use stdClass;
use Throwable;

final class McpFormServer
{
    public const PROTOCOL_VERSION = '2025-06-18';

    public const DEFAULT_SERVER_NAME = 'eidos-laravel-forms';

    public const DEFAULT_SERVER_VERSION = '3.0.0';

    public const ERROR_PARSE = -32700;

    public const ERROR_INVALID_REQUEST = -32600;

    public const ERROR_METHOD_NOT_FOUND = -32601;

    public const ERROR_INVALID_PARAMS = -32602;

    public const ERROR_INTERNAL = -32603;

    private const MAX_JSON_DEPTH = 64;

    private const MAX_FORM_KEY_LENGTH = 120;

    private const MAX_FIELD_PATH_LENGTH = 255;

    private const MAX_SEARCH_LENGTH = 255;

    private const MAX_LABEL_LENGTH = 255;

    private const MAX_DEPENDENCIES = 50;

    /** @var list<string> */
    private const INVALID_PARAMS_ERROR_CODES = [
        'mcp_form_not_exposed',
        'mcp_field_not_queryable',
        'mcp_invalid_params',
    ];

    /** @var list<string> */
    private const KNOWN_TOOLS = [
        'forms_list',
        'forms_describe',
        'forms_query_options',
        'forms_create_draft',
    ];

    public function __construct(
        private readonly McpDraftTool $draftTool,
        private readonly string $serverName = self::DEFAULT_SERVER_NAME,
        private readonly string $serverVersion = self::DEFAULT_SERVER_VERSION,
    ) {}

    /**
     * Handle a raw JSON-RPC 2.0 request body string.
     *
     * Returns `null` for notifications (e.g. `notifications/initialized`) so callers emit HTTP 204.
     *
     * @return array<string, mixed>|null
     */
    public function handleRaw(string $rawBody, Request $request): ?array
    {
        if (trim($rawBody) === '') {
            return $this->errorResponse(
                id: null,
                code: self::ERROR_PARSE,
                message: $this->translatedMessage('form-builder::form-builder.errors.mcp_parse_error', 'Invalid JSON payload.'),
            );
        }

        try {
            $decoded = json_decode($rawBody, false, self::MAX_JSON_DEPTH, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->errorResponse(
                id: null,
                code: self::ERROR_PARSE,
                message: $this->translatedMessage('form-builder::form-builder.errors.mcp_parse_error', 'Invalid JSON payload.'),
            );
        }

        if (! $decoded instanceof stdClass) {
            return $this->errorResponse(
                id: null,
                code: self::ERROR_INVALID_REQUEST,
                message: $this->translatedMessage('form-builder::form-builder.errors.mcp_invalid_request', 'Invalid JSON-RPC 2.0 request.'),
            );
        }

        return $this->dispatchObject($decoded, $request);
    }

    /**
     * Handle a pre-decoded JSON-RPC 2.0 request array.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    public function handle(array $payload, Request $request): ?array
    {
        try {
            $encoded = json_encode($payload, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->errorResponse(
                id: null,
                code: self::ERROR_INVALID_REQUEST,
                message: $this->translatedMessage('form-builder::form-builder.errors.mcp_invalid_request', 'Invalid JSON-RPC 2.0 request.'),
            );
        }

        return $this->handleRaw($encoded, $request);
    }

    /**
     * Return the canonical MCP tool definitions (shared by `tools/list` and `form-builder:mcp-manifest`).
     *
     * @return list<array{name: string, description: string, inputSchema: array<string, mixed>}>
     */
    public function toolDefinitions(): array
    {
        return [
            [
                'name' => 'forms_list',
                'description' => 'List Eidos forms explicitly exposed to MCP.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => new stdClass,
                ],
            ],
            [
                'name' => 'forms_describe',
                'description' => 'Describe an MCP-exposed form as Draft 2020-12 JSON Schema (omitting hidden, feature-pruned, and sensitive fields) with field metadata.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['formKey'],
                    'properties' => [
                        'formKey' => [
                            'type' => 'string',
                            'minLength' => 1,
                            'maxLength' => self::MAX_FORM_KEY_LENGTH,
                            'description' => 'Registered form key exposed to MCP.',
                        ],
                    ],
                ],
            ],
            [
                'name' => 'forms_query_options',
                'description' => 'Search remote options for a visible, editable, non-sensitive option-provider field.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['formKey', 'fieldPath'],
                    'properties' => [
                        'formKey' => [
                            'type' => 'string',
                            'minLength' => 1,
                            'maxLength' => self::MAX_FORM_KEY_LENGTH,
                            'description' => 'Registered form key exposed to MCP.',
                        ],
                        'fieldPath' => [
                            'type' => 'string',
                            'minLength' => 1,
                            'maxLength' => self::MAX_FIELD_PATH_LENGTH,
                            'description' => 'Dot-notation field path (e.g. "customer_id" or "items.*.product_id").',
                        ],
                        'search' => [
                            'type' => 'string',
                            'maxLength' => self::MAX_SEARCH_LENGTH,
                            'default' => '',
                            'description' => 'Search query string.',
                        ],
                        'dependencies' => [
                            'type' => 'object',
                            'additionalProperties' => true,
                            'default' => new stdClass,
                            'description' => 'Optional dependent field values used to scope remote options.',
                        ],
                    ],
                ],
            ],
            [
                'name' => 'forms_create_draft',
                'description' => 'Validate values and save a draft for human review. Draft-only: never submits the form or executes handle().',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['formKey', 'values'],
                    'properties' => [
                        'formKey' => [
                            'type' => 'string',
                            'minLength' => 1,
                            'maxLength' => self::MAX_FORM_KEY_LENGTH,
                            'description' => 'Registered form key exposed to MCP.',
                        ],
                        'values' => [
                            'type' => 'object',
                            'additionalProperties' => true,
                            'description' => 'Form field values to validate and store in the draft.',
                        ],
                        'label' => [
                            'type' => ['string', 'null'],
                            'maxLength' => self::MAX_LABEL_LENGTH,
                            'description' => 'Optional human-readable label for the created draft.',
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * Build the static MCP tool manifest exported by `form-builder:mcp-manifest`.
     *
     * @return array{
     *     protocolVersion: string,
     *     serverInfo: array{name: string, version: string},
     *     capabilities: array{tools: stdClass},
     *     tools: list<array{name: string, description: string, inputSchema: array<string, mixed>}>,
     *     forms: list<array{formKey: string, title: string, version: int, description: string|null}>,
     * }
     */
    public function manifest(): array
    {
        return [
            'protocolVersion' => self::PROTOCOL_VERSION,
            'serverInfo' => [
                'name' => $this->serverName,
                'version' => $this->serverVersion,
            ],
            'capabilities' => [
                'tools' => new stdClass,
            ],
            'tools' => $this->toolDefinitions(),
            'forms' => $this->draftTool->listForms([]),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function dispatchObject(stdClass $requestObject, Request $request): ?array
    {
        $jsonrpc = property_exists($requestObject, 'jsonrpc') ? $requestObject->jsonrpc : null;
        $method = property_exists($requestObject, 'method') ? $requestObject->method : null;

        if (! property_exists($requestObject, 'id')) {
            if ($jsonrpc !== '2.0' || ! is_string($method) || $method === '') {
                return $this->errorResponse(
                    id: null,
                    code: self::ERROR_INVALID_REQUEST,
                    message: $this->translatedMessage('form-builder::form-builder.errors.mcp_invalid_request', 'Invalid JSON-RPC 2.0 request.'),
                );
            }

            // Notifications omit `id`: return HTTP 204 without side effects or -32601 errors.
            return null;
        }

        $rawId = $requestObject->id;
        if (! is_string($rawId) && ! is_int($rawId)) {
            return $this->errorResponse(
                id: null,
                code: self::ERROR_INVALID_REQUEST,
                message: $this->translatedMessage('form-builder::form-builder.errors.mcp_invalid_request', 'Invalid JSON-RPC 2.0 request.'),
            );
        }

        $id = $rawId;

        if ($jsonrpc !== '2.0' || ! is_string($method) || $method === '') {
            return $this->errorResponse(
                id: $id,
                code: self::ERROR_INVALID_REQUEST,
                message: $this->translatedMessage('form-builder::form-builder.errors.mcp_invalid_request', 'Invalid JSON-RPC 2.0 request.'),
            );
        }

        if (str_starts_with($method, 'notifications/')) {
            return $this->errorResponse(
                id: $id,
                code: self::ERROR_INVALID_REQUEST,
                message: $this->translatedMessage('form-builder::form-builder.errors.mcp_invalid_request', 'Invalid JSON-RPC 2.0 request.'),
            );
        }

        $params = new stdClass;
        if (property_exists($requestObject, 'params')) {
            if ($requestObject->params === null) {
                $params = new stdClass;
            } elseif ($requestObject->params instanceof stdClass) {
                $params = $requestObject->params;
            } else {
                return $this->errorResponse(
                    id: $id,
                    code: self::ERROR_INVALID_PARAMS,
                    message: $this->translatedMessage('form-builder::form-builder.errors.mcp_invalid_params', 'Invalid parameters for the requested MCP tool.'),
                );
            }
        }

        $activeTool = null;
        if ($method === 'tools/call' && property_exists($params, 'name') && is_string($params->name) && in_array($params->name, self::KNOWN_TOOLS, true)) {
            $activeTool = $params->name;
        }

        try {
            return match ($method) {
                'initialize' => $this->resultResponse($id, [
                    'protocolVersion' => self::PROTOCOL_VERSION,
                    'capabilities' => [
                        'tools' => new stdClass,
                    ],
                    'serverInfo' => [
                        'name' => $this->serverName,
                        'version' => $this->serverVersion,
                    ],
                ]),
                'tools/list' => $this->resultResponse($id, [
                    'tools' => $this->toolDefinitions(),
                ]),
                'tools/call' => $this->handleToolCall($id, $params, $request),
                default => $this->errorResponse(
                    id: $id,
                    code: self::ERROR_METHOD_NOT_FOUND,
                    message: $this->translatedMessage('form-builder::form-builder.errors.mcp_method_not_found', 'The requested MCP method was not found.'),
                ),
            };
        } catch (FormBuilderException $exception) {
            if (in_array($exception->errorCode, self::INVALID_PARAMS_ERROR_CODES, true)) {
                return $this->errorResponse($id, self::ERROR_INVALID_PARAMS, $exception->getMessage());
            }

            if ($exception->errorCode === 'mcp_unauthenticated') {
                return $this->errorResponse(
                    $id,
                    self::ERROR_INVALID_REQUEST,
                    $this->translatedMessage('form-builder::form-builder.errors.mcp_unauthenticated', 'Authentication is required to access the MCP endpoint.'),
                );
            }

            $this->logInternalError($method, $exception, $activeTool, $exception->errorCode);

            return $this->errorResponse(
                id: $id,
                code: self::ERROR_INTERNAL,
                message: $this->translatedMessage('form-builder::form-builder.errors.mcp_internal_error', 'An internal error occurred while processing the MCP request.'),
            );
        } catch (Throwable $exception) {
            $this->logInternalError($method, $exception, $activeTool, null);

            return $this->errorResponse(
                id: $id,
                code: self::ERROR_INTERNAL,
                message: $this->translatedMessage('form-builder::form-builder.errors.mcp_internal_error', 'An internal error occurred while processing the MCP request.'),
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function handleToolCall(string|int $id, stdClass $params, Request $request): array
    {
        $toolName = property_exists($params, 'name') ? $params->name : null;
        if (! is_string($toolName) || trim($toolName) === '') {
            throw $this->invalidParamsException();
        }

        $arguments = new stdClass;
        if (property_exists($params, 'arguments')) {
            if ($params->arguments === null) {
                $arguments = new stdClass;
            } elseif ($params->arguments instanceof stdClass) {
                $arguments = $params->arguments;
            } else {
                throw $this->invalidParamsException();
            }
        }

        $result = match ($toolName) {
            'forms_list' => $this->callFormsList($arguments, $request),
            'forms_describe' => $this->callFormsDescribe($arguments, $request),
            'forms_query_options' => $this->callFormsQueryOptions($arguments, $request),
            'forms_create_draft' => $this->callFormsCreateDraft($arguments, $request),
            default => throw $this->invalidParamsException(),
        };

        $encoded = json_encode($result, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return $this->resultResponse($id, [
            'content' => [
                [
                    'type' => 'text',
                    'text' => $encoded,
                ],
            ],
            'structuredContent' => $result,
            'isError' => false,
        ]);
    }

    /**
     * @return array{forms: list<array{formKey: string, title: string, version: int, description: string|null}>}
     */
    private function callFormsList(stdClass $arguments, Request $request): array
    {
        $this->assertAllowedKeys($arguments, []);

        return [
            'forms' => $this->draftTool->listForms([
                'user' => $request->user(),
                'request' => $request,
            ]),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function callFormsDescribe(stdClass $arguments, Request $request): array
    {
        $this->assertAllowedKeys($arguments, ['formKey']);
        $formKey = $this->requireBoundedString($arguments, 'formKey', self::MAX_FORM_KEY_LENGTH);

        return $this->draftTool->describeForm($formKey, $request);
    }

    /**
     * @return array<string, mixed>
     */
    private function callFormsQueryOptions(stdClass $arguments, Request $request): array
    {
        $this->assertAllowedKeys($arguments, ['formKey', 'fieldPath', 'search', 'dependencies']);

        $formKey = $this->requireBoundedString($arguments, 'formKey', self::MAX_FORM_KEY_LENGTH);
        $fieldPath = $this->requireBoundedString($arguments, 'fieldPath', self::MAX_FIELD_PATH_LENGTH);

        $search = '';
        if (property_exists($arguments, 'search')) {
            if (
                ! is_string($arguments->search)
                || preg_match('/[\x00-\x1F\x7F]/', $arguments->search) === 1
                || mb_strlen($arguments->search) > self::MAX_SEARCH_LENGTH
            ) {
                throw $this->invalidParamsException();
            }

            $search = $arguments->search;
        }

        /** @var array<string, mixed> $dependencies */
        $dependencies = [];
        if (property_exists($arguments, 'dependencies')) {
            if (! $arguments->dependencies instanceof stdClass) {
                throw $this->invalidParamsException();
            }

            $dependencies = $this->stdClassToArray($arguments->dependencies);
            if (count($dependencies) > self::MAX_DEPENDENCIES) {
                throw $this->invalidParamsException();
            }
        }

        return $this->draftTool->queryOptions(
            formKey: $formKey,
            fieldPath: $fieldPath,
            search: $search,
            dependencies: $dependencies,
            request: $request,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function callFormsCreateDraft(stdClass $arguments, Request $request): array
    {
        $this->assertAllowedKeys($arguments, ['formKey', 'values', 'label']);

        $formKey = $this->requireBoundedString($arguments, 'formKey', self::MAX_FORM_KEY_LENGTH);

        if (! property_exists($arguments, 'values') || ! $arguments->values instanceof stdClass) {
            throw $this->invalidParamsException();
        }

        $values = $this->stdClassToArray($arguments->values);

        $label = null;
        if (property_exists($arguments, 'label') && $arguments->label !== null) {
            if (
                ! is_string($arguments->label)
                || preg_match('/[\x00-\x1F\x7F]/', $arguments->label) === 1
                || mb_strlen($arguments->label) > self::MAX_LABEL_LENGTH
            ) {
                throw $this->invalidParamsException();
            }

            $label = $arguments->label;
        }

        return $this->draftTool->createDraft(
            formKey: $formKey,
            values: $values,
            label: $label,
            request: $request,
        );
    }

    /**
     * @param  list<string>  $allowedKeys
     */
    private function assertAllowedKeys(stdClass $object, array $allowedKeys): void
    {
        foreach (array_keys(get_object_vars($object)) as $key) {
            if (! in_array($key, $allowedKeys, true)) {
                throw $this->invalidParamsException();
            }
        }
    }

    private function requireBoundedString(stdClass $object, string $key, int $maxLength): string
    {
        if (! property_exists($object, $key) || ! is_string($object->{$key})) {
            throw $this->invalidParamsException();
        }

        $value = $object->{$key};
        if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw $this->invalidParamsException();
        }

        $trimmed = trim($value);
        if ($trimmed === '' || mb_strlen($trimmed) > $maxLength) {
            throw $this->invalidParamsException();
        }

        return $trimmed;
    }

    /**
     * @return array<string, mixed>
     */
    private function stdClassToArray(stdClass $object): array
    {
        $encoded = json_encode($object, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $decoded = json_decode($encoded, true, self::MAX_JSON_DEPTH, JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            throw $this->invalidParamsException();
        }

        /** @var array<string, mixed> $result */
        $result = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array{jsonrpc: '2.0', id: string|int, result: array<string, mixed>}
     */
    private function resultResponse(string|int $id, array $result): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => $result,
        ];
    }

    /**
     * @return array{jsonrpc: '2.0', id: string|int|null, error: array{code: int, message: string}}
     */
    private function errorResponse(string|int|null $id, int $code, string $message): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
        ];
    }

    private function invalidParamsException(): FormBuilderException
    {
        return new FormBuilderException(
            message: $this->translatedMessage('form-builder::form-builder.errors.mcp_invalid_params', 'Invalid parameters for the requested MCP tool.'),
            errorCode: 'mcp_invalid_params',
            statusCode: 422,
        );
    }

    private function translatedMessage(string $key, string $fallback): string
    {
        $translated = trans($key);

        return is_string($translated) && $translated !== '' && $translated !== $key
            ? $translated
            : $fallback;
    }

    private function logInternalError(string $method, Throwable $exception, ?string $tool = null, ?string $errorCode = null): void
    {
        try {
            if (IlluminateContainer::getInstance()->bound('log')) {
                $context = [
                    'method' => $method,
                    'exception' => $exception::class,
                ];

                if ($tool !== null) {
                    $context['tool'] = $tool;
                }

                if ($errorCode !== null) {
                    $context['error_code'] = $errorCode;
                }

                Log::error('MCP form server internal error.', $context);
            }
        } catch (Throwable) {
            // Logging failures must never break JSON-RPC error responses.
        }
    }
}
