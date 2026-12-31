<?php

declare(strict_types=1);

namespace ControleOnline\Gateway;

use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Calls the API over HTTP with the credential of the current MCP request (api-community#1144).
 *
 * Only the bearer token and the language are forwarded. The tenant is a signed claim of that token and the API
 * reads it from there, so a tenant header from the client never reaches it.
 */
final class ApiClient
{
    /** Set on the MCP request when the API refuses its token, so the answer is a 401 and the client signs in again. */
    public const REJECTED_ATTRIBUTE = 'mcp_token_rejected';

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly RequestStack $requestStack,
        private readonly string $apiUrl,
        private readonly float $timeout = 120.0,
    ) {
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $body
     * @return array{status: int, body: mixed}
     */
    public function request(string $method, string $path, array $query = [], ?array $body = null): array
    {
        $current = $this->requestStack->getMainRequest();
        $headers = [
            'Accept' => 'application/json, application/ld+json;q=0.9',
            'Authorization' => (string) $current?->headers->get('Authorization'),
        ];
        if ($language = $current?->headers->get('Accept-Language')) {
            $headers['Accept-Language'] = $language;
        }
        // Redirects are not followed: the token goes to the API and nowhere else.
        $options = ['max_redirects' => 0, 'timeout' => $this->timeout, 'max_duration' => $this->timeout];
        if ($body !== null) {
            $headers['Content-Type'] = $method === 'PATCH' ? 'application/merge-patch+json' : 'application/json';
            $options['body'] = json_encode(
                $body === [] ? new \stdClass() : $body,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
            );
        }

        $url = rtrim($this->apiUrl, '/') . $path . ($query === [] ? '' : '?' . http_build_query(self::textBooleans($query)));
        $response = $this->http->request($method, $url, $options + ['headers' => $headers]);
        $status = $response->getStatusCode();
        if ($status === 401) {
            $current?->attributes->set(self::REJECTED_ATTRIBUTE, true);
        }
        $raw = $response->getContent(false);
        $decoded = json_decode($raw, true);

        return ['status' => $status, 'body' => $raw === '' || json_last_error() === JSON_ERROR_NONE ? $decoded : $raw];
    }

    /** http_build_query writes false as 0, which some filters read as text. */
    private static function textBooleans(array $query): array
    {
        return array_map(static fn (mixed $value): mixed => is_bool($value) ? ($value ? 'true' : 'false') : $value, $query);
    }
}
