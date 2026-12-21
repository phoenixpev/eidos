<?php

declare(strict_types=1);

namespace Eidos\Forms\Http\Middleware;

use Closure;
use Eidos\Forms\Http\Controllers\McpController;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureMcpEnabled
{
    public function __construct(
        private readonly ConfigRepository $config,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($this->config->get('form-builder.mcp.enabled', false) !== true) {
            return new JsonResponse([
                'error' => 'mcp_disabled',
                'message' => McpController::translatedMessage(
                    'form-builder::form-builder.errors.mcp_disabled',
                    'The MCP server endpoint is not enabled.',
                ),
            ], 404, McpController::SECURITY_HEADERS);
        }

        return $next($request);
    }
}
