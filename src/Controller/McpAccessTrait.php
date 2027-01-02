<?php

declare(strict_types=1);

namespace ControleOnline\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Entry guard of the MCP endpoints. Clients end the session on a 401, so it is only for requests
 * without a valid session; an authenticated user without a role in the domain's companies gets a 403.
 */
trait McpAccessTrait
{
    /**
     * @param array<string, string> $headers
     * @param array<string, string> $challenge extra headers of the 401 (WWW-Authenticate)
     */
    private function denyUnlessHuman(array $headers, array $challenge = []): ?JsonResponse
    {
        if ($this->authorizationChecker->isGranted('ROLE_HUMAN')) {
            return null;
        }
        if (!$this->authorizationChecker->isGranted('IS_AUTHENTICATED_FULLY')) {
            return new JsonResponse(['error' => 'Authentication required'], Response::HTTP_UNAUTHORIZED, $headers + $challenge);
        }

        return new JsonResponse(
            ['error' => 'Seu usuário não tem permissão para usar este recurso neste endereço.', 'code' => 'ACCESS_DENIED'],
            Response::HTTP_FORBIDDEN,
            $headers
        );
    }
}
