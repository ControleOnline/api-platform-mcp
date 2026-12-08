<?php

declare(strict_types=1);

namespace ControleOnline\Controller;

use ControleOnline\Service\McpChatService;
use ControleOnline\Service\McpChatVoice;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/** Voice of the company AI (answers in audio, api-whisper#19), configured in the MANAGER. */
#[Route('/mcp')]
class McpChatVoiceController
{
    public function __construct(
        private readonly McpChatService $chatService,
        private readonly McpChatVoice $voice,
        private readonly AuthorizationCheckerInterface $authorizationChecker,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /** Saved settings + installed voices. */
    #[Route('/chat/voice', name: 'controleonline_mcp_chat_voice_get', methods: ['GET', 'OPTIONS'])]
    public function get(Request $request): Response
    {
        return $this->handle($request, function () use ($request) {
            $companyId = $request->query->get('company_id');

            return $this->voice->forUi($this->chatService->companyFor(is_numeric($companyId) ? (int) $companyId : null));
        });
    }

    #[Route('/chat/voice', name: 'controleonline_mcp_chat_voice_put', methods: ['PUT', 'POST'])]
    public function save(Request $request): Response
    {
        return $this->handle($request, function () use ($request) {
            $payload = $this->payload($request);

            return ['config' => $this->voice->save($this->company($payload), is_array($payload['config'] ?? null) ? $payload['config'] : $payload)];
        });
    }

    /** A sample of the voice with the settings on screen (base64 OGG/Opus). */
    #[Route('/chat/voice/preview', name: 'controleonline_mcp_chat_voice_preview', methods: ['POST', 'OPTIONS'])]
    public function preview(Request $request): Response
    {
        return $this->handle($request, function () use ($request) {
            $payload = $this->payload($request);
            $company = $this->company($payload);
            try {
                return $this->voice->preview($company, is_array($payload['config'] ?? null) ? $payload['config'] + ['text' => $payload['text'] ?? ''] : $payload);
            } catch (\Throwable $e) {
                // The detail (api-whisper address, HTTP status) stays in the log.
                $this->logger?->warning('AI voice preview failed: ' . $e->getMessage());
                throw new \RuntimeException('Não foi possível gerar a prévia agora. Tente novamente em instantes.');
            }
        });
    }

    private function handle(Request $request, callable $action): Response
    {
        if ($request->getMethod() === 'OPTIONS') {
            return new Response('', Response::HTTP_NO_CONTENT, $this->corsHeaders());
        }
        if (!$this->authorizationChecker->isGranted('ROLE_HUMAN')) {
            return new JsonResponse(['error' => 'Authentication required'], Response::HTTP_UNAUTHORIZED, $this->corsHeaders());
        }
        try {
            return new JsonResponse($action(), Response::HTTP_OK, $this->corsHeaders());
        } catch (\Throwable $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST, $this->corsHeaders());
        }
    }

    /** @return array<string, mixed> */
    private function payload(Request $request): array
    {
        $payload = json_decode($request->getContent() ?: '{}', true);
        if (!is_array($payload)) {
            throw new \InvalidArgumentException('Invalid JSON');
        }

        return $payload;
    }

    /** @param array<string, mixed> $payload */
    private function company(array $payload): \ControleOnline\Entity\People
    {
        return $this->chatService->companyFor(isset($payload['company_id']) && is_numeric($payload['company_id']) ? (int) $payload['company_id'] : null);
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
