<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Runs an API endpoint for an MCP tool as a sub-request of the current /mcp request (api-community#549).
 *
 * The sub-request goes through the same kernel as an HTTP call: routing, API Platform validation, resource
 * security and error handling are the API's own. It carries the caller's credentials and tenant (Authorization,
 * API-TOKEN, app-domain...) and the already authenticated token, so the tool can do only what the user can do.
 */
class McpApiRequestDispatcher
{
    /** Headers rebuilt for the sub-request instead of copied from the MCP request. */
    private const REBUILT_HEADERS = ['content-type', 'content-length', 'accept', 'accept-encoding', 'transfer-encoding'];

    public function __construct(
        private readonly HttpKernelInterface $kernel,
        private readonly RequestStack $requestStack,
    ) {
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $body
     * @return array{status: int, body: mixed}
     */
    public function dispatch(string $method, string $path, array $query = [], ?array $body = null): array
    {
        $main = $this->requestStack->getMainRequest();
        $content = $body === null ? null : json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        // Query in the URI for every method (Request::create would send it as form fields on POST/PUT/PATCH).
        $uri = ($main?->getSchemeAndHttpHost() ?? '') . $path . ($query === [] ? '' : '?' . http_build_query($query));

        $request = Request::create($uri, $method, [], $main?->cookies->all() ?? [], [], [], $content);
        foreach ($main?->headers->all() ?? [] as $name => $values) {
            if (!in_array(strtolower((string) $name), self::REBUILT_HEADERS, true)) {
                $request->headers->set((string) $name, $values);
            }
        }
        if ($main !== null && $main->attributes->has('app-domain')) {
            $request->attributes->set('app-domain', $main->attributes->get('app-domain'));
        }
        $request->headers->set('Accept', 'application/json, application/ld+json;q=0.9');
        if ($content !== null) {
            $request->headers->set('Content-Type', $method === 'PATCH' ? 'application/merge-patch+json' : 'application/json');
        }

        // catch: true -> exceptions become the API's own error responses (status and message).
        $response = $this->kernel->handle($request, HttpKernelInterface::SUB_REQUEST, true);
        $raw = (string) $response->getContent();
        $decoded = $raw === '' ? null : json_decode($raw, true);

        return [
            'status' => $response->getStatusCode(),
            'body' => $raw === '' || json_last_error() === JSON_ERROR_NONE ? $decoded : $raw,
        ];
    }
}
