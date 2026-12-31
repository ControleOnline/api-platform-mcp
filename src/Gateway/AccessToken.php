<?php

declare(strict_types=1);

namespace ControleOnline\Gateway;

use Symfony\Component\HttpFoundation\Request;

/**
 * First look at the bearer token: is it addressed to this service and still current? The signature is verified by
 * the API, which holds the key and receives the token on every call; nothing is granted here.
 */
final class AccessToken
{
    public function __construct(private readonly string $resource)
    {
    }

    /** @return array<string, mixed>|null claims, or null when the token cannot be used here */
    public function claims(Request $request): ?array
    {
        if (preg_match('/^Bearer\s+([\w-]+)\.([\w-]+)\.([\w-]+)$/iD', trim((string) $request->headers->get('Authorization')), $parts) !== 1) {
            return null;
        }
        $claims = json_decode((string) base64_decode(strtr($parts[2], '-_', '+/')), true);
        $usable = is_array($claims)
            && $this->resource !== ''
            && is_string($claims['aud'] ?? null)
            && rtrim($claims['aud'], '/') === rtrim($this->resource, '/')
            && is_int($claims['exp'] ?? null)
            && $claims['exp'] >= time();

        return $usable ? $claims : null;
    }
}
