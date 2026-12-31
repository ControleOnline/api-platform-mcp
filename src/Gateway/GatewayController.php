<?php

declare(strict_types=1);

namespace ControleOnline\Gateway;

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The MCP protocol over HTTP and nothing else: tools, permissions and data come from the API (api-community#1144).
 * Routed by config/gateway/routes.yaml, which only the MCP service imports.
 */
final class GatewayController
{
    private const METADATA_PATH = '/.well-known/oauth-protected-resource';
    private const CORS = [
        'Access-Control-Allow-Origin' => '*',
        'Access-Control-Allow-Methods' => 'GET, POST, OPTIONS',
        'Access-Control-Allow-Headers' => 'Content-Type, Authorization, Accept, MCP-Protocol-Version',
        'Access-Control-Expose-Headers' => 'WWW-Authenticate',
    ];

    public function __construct(
        private readonly McpProtocol $protocol,
        private readonly CatalogReader $catalog,
        private readonly AccessToken $accessToken,
        private readonly string $resource,
        private readonly string $authorizationServer,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function mcp(Request $request): Response
    {
        if ($request->getMethod() === 'OPTIONS') {
            return new Response('', Response::HTTP_NO_CONTENT, self::CORS);
        }

        $claims = $this->accessToken->claims($request);
        if ($claims === null) {
            return $this->unauthorized();
        }
        // Decides what is offered; the API is what enforces it.
        $mayWrite = in_array('mcp:write', explode(' ', (string) ($claims['scope'] ?? '')), true);

        try {
            // Any method, even initialize, needs a token the API accepts. Cached, so the tool calls reuse it.
            $this->catalog->catalog();
        } catch (\Throwable $exception) {
            return $this->refused($request, $exception);
        }

        if ($request->getMethod() === 'GET') {
            return new JsonResponse($this->protocol->describe(), headers: self::CORS);
        }

        $payload = json_decode($request->getContent(), true);
        if (!is_array($payload)) {
            return new JsonResponse(
                ['jsonrpc' => '2.0', 'error' => ['code' => -32700, 'message' => 'Parse error'], 'id' => null],
                Response::HTTP_BAD_REQUEST,
                self::CORS
            );
        }

        $answer = $this->protocol->handle($payload, $mayWrite);
        if ($request->attributes->has(CatalogReader::REJECTED_ATTRIBUTE)) {
            return $this->unauthorized();
        }

        return $answer === null
            ? new Response('', Response::HTTP_ACCEPTED, self::CORS)
            : (new JsonResponse(headers: self::CORS))->setEncodingOptions(JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)->setData($answer);
    }

    /** RFC 9728: tells MCP clients that they sign in at the API. */
    public function metadata(): JsonResponse
    {
        return new JsonResponse([
            'resource' => $this->resource,
            'authorization_servers' => [$this->authorizationServer],
            'scopes_supported' => ['mcp:read', 'mcp:write'],
            'bearer_methods_supported' => ['header'],
        ], headers: self::CORS);
    }

    private function refused(Request $request, \Throwable $exception): Response
    {
        if ($request->attributes->has(CatalogReader::REJECTED_ATTRIBUTE)) {
            return $this->unauthorized();
        }
        if ($exception->getCode() === Response::HTTP_FORBIDDEN) {
            return new JsonResponse(['error' => 'insufficient_scope'], Response::HTTP_FORBIDDEN, self::CORS);
        }
        $this->logger?->error('The API did not provide the catalog', ['exception' => $exception]);

        return new JsonResponse(['error' => 'api_unavailable'], Response::HTTP_BAD_GATEWAY, self::CORS);
    }

    private function unauthorized(): JsonResponse
    {
        return new JsonResponse(['error' => 'invalid_token'], Response::HTTP_UNAUTHORIZED, self::CORS + [
            'WWW-Authenticate' => sprintf(
                'Bearer realm="ControleOnline MCP", error="invalid_token", resource_metadata="%s%s"',
                rtrim($this->resource, '/'),
                self::METADATA_PATH
            ),
        ]);
    }
}
