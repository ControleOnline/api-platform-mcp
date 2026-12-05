<?php

declare(strict_types=1);

namespace ControleOnline\Controller;

use ControleOnline\Service\McpChatService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Chat UI backend for /mcp front: uses Task type=ia + TaskInteration.
 * Does not replace the JSON-RPC MCP endpoint on /mcp.
 */
#[Route('/mcp')]
class McpChatController
{
    public function __construct(
        private readonly McpChatService $chatService,
        private readonly AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    #[Route('/chat/providers', name: 'controleonline_mcp_chat_providers', methods: ['GET', 'OPTIONS'])]
    public function providers(Request $request): Response
    {
        if ($request->getMethod() === 'OPTIONS') {
            return new Response('', Response::HTTP_NO_CONTENT, $this->corsHeaders());
        }
        if (!$this->authorizationChecker->isGranted('ROLE_HUMAN')) {
            return new JsonResponse(['error' => 'Authentication required'], Response::HTTP_UNAUTHORIZED, $this->corsHeaders());
        }

        return new JsonResponse(
            (function () use ($request) {
                $companyId = $request->query->get('company_id');
                $cid = is_numeric($companyId) ? (int) $companyId : null;
                return [
                    'providers' => $this->chatService->listConfiguredProviders($cid),
                    'default' => $this->chatService->defaultProvider($cid),
                ];
            })(),
            Response::HTTP_OK,
            $this->corsHeaders()
        );
    }


    #[Route('/chat/config', name: 'controleonline_mcp_chat_config_get', methods: ['GET', 'OPTIONS'])]
    public function getConfig(Request $request): Response
    {
        if ($request->getMethod() === 'OPTIONS') {
            return new Response('', Response::HTTP_NO_CONTENT, $this->corsHeaders());
        }
        if (!$this->authorizationChecker->isGranted('ROLE_HUMAN')) {
            return new JsonResponse(['error' => 'Authentication required'], Response::HTTP_UNAUTHORIZED, $this->corsHeaders());
        }
        $companyId = $request->query->get('company_id');
        $cid = is_numeric($companyId) ? (int) $companyId : null;
        try {
            return new JsonResponse($this->chatService->getProvidersConfigForUi($cid), Response::HTTP_OK, $this->corsHeaders());
        } catch (\Throwable $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST, $this->corsHeaders());
        }
    }

    #[Route('/chat/config', name: 'controleonline_mcp_chat_config_put', methods: ['PUT', 'POST'])]
    public function saveConfig(Request $request): Response
    {
        if (!$this->authorizationChecker->isGranted('ROLE_HUMAN')) {
            return new JsonResponse(['error' => 'Authentication required'], Response::HTTP_UNAUTHORIZED, $this->corsHeaders());
        }
        $payload = json_decode($request->getContent() ?: '{}', true);
        if (!is_array($payload)) {
            return new JsonResponse(['error' => 'Invalid JSON'], Response::HTTP_BAD_REQUEST, $this->corsHeaders());
        }
        $providers = is_array($payload['providers'] ?? null) ? $payload['providers'] : [];
        $cid = isset($payload['company_id']) && is_numeric($payload['company_id']) ? (int) $payload['company_id'] : null;
        try {
            $knowledge = is_array($payload['knowledge_sources'] ?? null) ? $payload['knowledge_sources'] : null;

            return new JsonResponse($this->chatService->saveProvidersConfig($providers, $cid, $knowledge), Response::HTTP_OK, $this->corsHeaders());
        } catch (\Throwable $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST, $this->corsHeaders());
        }
    }

    /** Post types (WordPress) / categories (MediaWiki) of a knowledge source, to choose what enters the AI (#1805). */
    #[Route('/chat/knowledge/options', name: 'controleonline_mcp_chat_knowledge_options', methods: ['POST', 'OPTIONS'])]
    public function knowledgeOptions(Request $request): Response
    {
        if ($request->getMethod() === 'OPTIONS') {
            return new Response('', Response::HTTP_NO_CONTENT, $this->corsHeaders());
        }
        if (!$this->authorizationChecker->isGranted('ROLE_HUMAN')) {
            return new JsonResponse(['error' => 'Authentication required'], Response::HTTP_UNAUTHORIZED, $this->corsHeaders());
        }
        $payload = json_decode($request->getContent() ?: '{}', true);
        $source = is_array($payload['source'] ?? null) ? $payload['source'] : [];
        $cid = isset($payload['company_id']) && is_numeric($payload['company_id']) ? (int) $payload['company_id'] : null;
        try {
            return new JsonResponse($this->chatService->knowledgeSourceOptions($source, $cid), Response::HTTP_OK, $this->corsHeaders());
        } catch (\Throwable $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST, $this->corsHeaders());
        }
    }

    /** Instructions of the company's AI: defaults, what the company changed, and the help of each one (#1771). */
    #[Route('/chat/instructions', name: 'controleonline_mcp_chat_instructions_get', methods: ['GET', 'OPTIONS'])]
    public function getInstructions(Request $request): Response
    {
        if ($request->getMethod() === 'OPTIONS') {
            return new Response('', Response::HTTP_NO_CONTENT, $this->corsHeaders());
        }
        if (!$this->authorizationChecker->isGranted('ROLE_HUMAN')) {
            return new JsonResponse(['error' => 'Authentication required'], Response::HTTP_UNAUTHORIZED, $this->corsHeaders());
        }
        $companyId = $request->query->get('company_id');
        try {
            return new JsonResponse(
                $this->chatService->getInstructionsForUi(is_numeric($companyId) ? (int) $companyId : null),
                Response::HTTP_OK,
                $this->corsHeaders()
            );
        } catch (\Throwable $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST, $this->corsHeaders());
        }
    }

    #[Route('/chat/instructions', name: 'controleonline_mcp_chat_instructions_put', methods: ['PUT', 'POST'])]
    public function saveInstructions(Request $request): Response
    {
        if (!$this->authorizationChecker->isGranted('ROLE_HUMAN')) {
            return new JsonResponse(['error' => 'Authentication required'], Response::HTTP_UNAUTHORIZED, $this->corsHeaders());
        }
        $payload = json_decode($request->getContent() ?: '{}', true);
        if (!is_array($payload) || !is_array($payload['instructions'] ?? null)) {
            return new JsonResponse(['error' => 'instructions must be an object {key: text}'], Response::HTTP_BAD_REQUEST, $this->corsHeaders());
        }
        $cid = isset($payload['company_id']) && is_numeric($payload['company_id']) ? (int) $payload['company_id'] : null;
        try {
            return new JsonResponse($this->chatService->saveInstructions($payload['instructions'], $cid), Response::HTTP_OK, $this->corsHeaders());
        } catch (\Throwable $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST, $this->corsHeaders());
        }
    }

    #[Route('/chat', name: 'controleonline_mcp_chat', methods: ['POST', 'OPTIONS'])]
    public function chat(Request $request): Response
    {
        if ($request->getMethod() === 'OPTIONS') {
            return new Response('', Response::HTTP_NO_CONTENT, $this->corsHeaders());
        }
        if (!$this->authorizationChecker->isGranted('ROLE_HUMAN')) {
            return new JsonResponse(['error' => 'Authentication required'], Response::HTTP_UNAUTHORIZED, $this->corsHeaders());
        }

        $payload = json_decode($request->getContent() ?: '{}', true);
        if (!is_array($payload)) {
            return new JsonResponse(['error' => 'Invalid JSON'], Response::HTTP_BAD_REQUEST, $this->corsHeaders());
        }

        try {
            $result = $this->chatService->chat($payload);
            return new JsonResponse($result, Response::HTTP_OK, $this->corsHeaders());
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST, $this->corsHeaders());
        } catch (\Throwable $e) {
            return new JsonResponse(['error' => 'Chat failed: ' . $e->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR, $this->corsHeaders());
        }
    }

    #[Route('/chat/handoff', name: 'controleonline_mcp_chat_handoff', methods: ['POST', 'OPTIONS'])]
    public function handoff(Request $request): Response
    {
        if ($request->getMethod() === 'OPTIONS') {
            return new Response('', Response::HTTP_NO_CONTENT, $this->corsHeaders());
        }
        if (!$this->authorizationChecker->isGranted('ROLE_HUMAN')) {
            return new JsonResponse(['error' => 'Authentication required'], Response::HTTP_UNAUTHORIZED, $this->corsHeaders());
        }
        $payload = json_decode($request->getContent() ?: '{}', true);
        if (!is_array($payload) || empty($payload['task_id']) || empty($payload['type'])) {
            return new JsonResponse(['error' => 'task_id and type are required'], Response::HTTP_BAD_REQUEST, $this->corsHeaders());
        }
        try {
            $result = $this->chatService->humanHandoff(
                (int) $payload['task_id'],
                (string) $payload['type'],
                isset($payload['company_id']) ? (int) $payload['company_id'] : null,
            );

            return new JsonResponse($result, Response::HTTP_OK, $this->corsHeaders());
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST, $this->corsHeaders());
        }
    }

    /** Chooses which connected AI the company's /ai uses. */
    #[Route('/chat/default', name: 'controleonline_mcp_chat_default', methods: ['PUT', 'POST', 'OPTIONS'])]
    public function setDefault(Request $request): Response
    {
        if ($request->getMethod() === 'OPTIONS') {
            return new Response('', Response::HTTP_NO_CONTENT, $this->corsHeaders());
        }
        if (!$this->authorizationChecker->isGranted('ROLE_HUMAN')) {
            return new JsonResponse(['error' => 'Authentication required'], Response::HTTP_UNAUTHORIZED, $this->corsHeaders());
        }
        $payload = json_decode($request->getContent() ?: '{}', true);
        if (!is_array($payload) || empty($payload['provider'])) {
            return new JsonResponse(['error' => 'provider is required'], Response::HTTP_BAD_REQUEST, $this->corsHeaders());
        }
        try {
            return new JsonResponse($this->chatService->setDefaultProvider(
                (string) $payload['provider'],
                isset($payload['company_id']) ? (int) $payload['company_id'] : null,
            ), Response::HTTP_OK, $this->corsHeaders());
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST, $this->corsHeaders());
        }
    }

    /** Puts the company AI on a customer ticket (CRM/support); it makes the first contact. */
    #[Route('/chat/assign', name: 'controleonline_mcp_chat_assign', methods: ['POST', 'OPTIONS'])]
    public function assign(Request $request): Response
    {
        if ($request->getMethod() === 'OPTIONS') {
            return new Response('', Response::HTTP_NO_CONTENT, $this->corsHeaders());
        }
        if (!$this->authorizationChecker->isGranted('ROLE_HUMAN')) {
            return new JsonResponse(['error' => 'Authentication required'], Response::HTTP_UNAUTHORIZED, $this->corsHeaders());
        }
        $payload = json_decode($request->getContent() ?: '{}', true);
        if (!is_array($payload) || empty($payload['task_id'])) {
            return new JsonResponse(['error' => 'task_id is required'], Response::HTTP_BAD_REQUEST, $this->corsHeaders());
        }
        try {
            return new JsonResponse($this->chatService->assign(
                (int) $payload['task_id'],
                isset($payload['instructions']) ? (string) $payload['instructions'] : null,
                isset($payload['provider']) ? (string) $payload['provider'] : null,
                isset($payload['company_id']) ? (int) $payload['company_id'] : null,
            ), Response::HTTP_OK, $this->corsHeaders());
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST, $this->corsHeaders());
        }
    }

    /** @return array<string, string> */
    private function corsHeaders(): array
    {
        return [
            'Access-Control-Allow-Origin' => '*',
            'Access-Control-Allow-Methods' => 'GET, POST, PUT, OPTIONS',
            'Access-Control-Allow-Headers' => 'Content-Type, Authorization, Accept',
            'Content-Type' => 'application/json',
        ];
    }
}
