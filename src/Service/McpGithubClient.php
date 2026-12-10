<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;

/**
 * GitHub REST client of the server, limited to the ControleOnline organization (app-community#1878).
 *
 * The token (env GITHUB_ISSUES_TOKEN) stays on the server: it is never returned in a tool result nor given to an AI.
 * Used by the GitHub MCP tools (McpGithubTools) and by server routines (McpHandoffReviewRoutine); the AI reaches
 * GitHub only through those MCP tools.
 */
final class McpGithubClient
{
    public const ORG = 'ControleOnline';

    public static function enabled(): bool
    {
        return self::env('GITHUB_ISSUES_TOKEN') !== '';
    }

    /** Any repository of the organization (the token only reaches it), e.g. app-community, ui-crm, lave-go. */
    public static function allowedRepository(string $repo): bool
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$/', $repo) === 1 && !str_contains($repo, '..');
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{status: int, body: array<mixed>}
     */
    public static function request(string $method, string $path, array $payload = []): array
    {
        $options = [
            'timeout' => 20,
            'http_errors' => false,
            'headers' => [
                'Authorization' => 'Bearer ' . self::env('GITHUB_ISSUES_TOKEN'),
                'Accept' => 'application/vnd.github+json',
                'X-GitHub-Api-Version' => '2022-11-28',
                'User-Agent' => 'ControleOnline-Api',
            ],
        ];
        if ($method !== 'GET') {
            $options['json'] = $payload;
        }
        try {
            $response = (new Client(['base_uri' => 'https://api.github.com']))->request($method, $path, $options);
        } catch (GuzzleException) {
            // The exception message may carry the request (and its headers): never pass it on.
            return ['status' => 0, 'body' => ['message' => 'GitHub unreachable']];
        }
        $body = json_decode((string) $response->getBody(), true);

        return ['status' => $response->getStatusCode(), 'body' => is_array($body) ? $body : []];
    }

    private static function env(string $key): string
    {
        $value = $_SERVER[$key] ?? $_ENV[$key] ?? getenv($key);

        return is_string($value) ? trim($value) : '';
    }
}
