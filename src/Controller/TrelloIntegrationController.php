<?php

declare(strict_types=1);

namespace ControleOnline\Controller;

use ControleOnline\Entity\People;
use ControleOnline\Service\McpTrelloClient;
use ControleOnline\Service\McpTrelloWebhook;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Public Trello endpoints of the "Controle Online" Trello app (api-platform-mcp#166):
 * - /integrations/trello/oauth/callback: Trello returns the token in the URL fragment, which the browser never
 *   sends; a small page posts it back here with the signed single-use state, and the token is kept as PENDING until
 *   the person who started the flow confirms it (trello_confirm_connection).
 * - /integrations/trello/webhook: HEAD answers Trello's verification; POST checks X-Trello-Webhook, then the company
 *   webhook key and the registered board (McpTrelloWebhook::authorized) before handling the event.
 *
 * Both paths must be PUBLIC_ACCESS in the API firewall; they authenticate by the signed state / webhook signature.
 */
#[Route('/integrations/trello')]
class TrelloIntegrationController
{
    public function __construct(
        private readonly McpTrelloClient $trello,
        private readonly McpTrelloWebhook $webhook,
        private readonly EntityManagerInterface $em,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    #[Route('/oauth/callback', name: 'controleonline_trello_oauth_callback', methods: ['GET', 'POST'])]
    public function callback(Request $request): Response
    {
        if ($request->isMethod('GET')) {
            return $this->page('Conectando ao Trello…', 'Aguarde um instante.', self::RELAY_SCRIPT);
        }
        $state = McpTrelloClient::verifyState((string) $request->request->get('state', ''));
        $company = $state ? $this->em->find(People::class, $state['company']) : null;
        if (!$company instanceof People || !$this->trello->consumeState($company, $state['nonce'])) {
            return $this->page('Não foi possível conectar o Trello', 'O link expirou, já foi usado ou é inválido. Volte ao app e gere um novo link.', '', Response::HTTP_BAD_REQUEST);
        }
        try {
            $member = $this->trello->connect($company, (string) $request->request->get('token', ''), $state['people']);
        } catch (\Throwable $e) {
            $this->logger?->warning('Trello OAuth callback failed', ['company' => $state['company'], 'error' => $e->getMessage()]);

            return $this->page('Não foi possível conectar o Trello', 'O Trello não confirmou a autorização. Volte ao app e tente de novo.', '', Response::HTTP_BAD_REQUEST);
        }

        // Not active yet: whoever approved on Trello may not be the person who generated the link.
        return $this->page('Autorização recebida', 'Conta ' . $member['name'] . ' (' . $member['member'] . ') autorizada. Volte ao app e confirme a conexão para ativá-la.');
    }

    #[Route('/webhook', name: 'controleonline_trello_webhook', methods: ['HEAD', 'GET', 'POST'])]
    public function webhook(Request $request): Response
    {
        // Trello checks the callback URL with a HEAD (and some proxies turn it into GET) before creating the webhook.
        if (!$request->isMethod('POST')) {
            return new Response('', Response::HTTP_OK);
        }
        $body = $request->getContent();
        // Trello signs the exact callback URL it was given (webhookUrl()), so the raw query string is used.
        $query = (string) $request->server->get('QUERY_STRING', '');
        $callbackUrl = McpTrelloClient::publicUrl() . McpTrelloClient::WEBHOOK_PATH . ($query !== '' ? '?' . $query : '');
        if (!McpTrelloClient::validWebhookSignature($body, $callbackUrl, (string) $request->headers->get('X-Trello-Webhook', ''))) {
            return new JsonResponse(['error' => 'Invalid signature'], Response::HTTP_UNAUTHORIZED);
        }
        $companyId = (int) $request->query->get('company', 0);
        $company = $companyId > 0 ? $this->em->find(People::class, $companyId) : null;
        $payload = json_decode($body, true);
        if (!$company instanceof People || !is_array($payload)) {
            // 200 so Trello does not retry forever an event no company can take.
            return new JsonResponse(['action' => 'ignore']);
        }

        return new JsonResponse($this->webhook->handle($company, $payload, (string) $request->query->get('key', '')));
    }

    private const RELAY_SCRIPT = <<<'JS'
        <form id="f" method="post"><input type="hidden" name="state"><input type="hidden" name="token"></form>
        <script>
        (function () {
          var token = new URLSearchParams(location.hash.slice(1)).get('token') || '';
          var state = new URLSearchParams(location.search).get('state') || '';
          var f = document.getElementById('f');
          f.state.value = state; f.token.value = token;
          history.replaceState(null, '', location.pathname);
          f.submit();
        })();
        </script>
        JS;

    private function page(string $title, string $message, string $extra = '', int $status = Response::HTTP_OK): Response
    {
        $app = htmlspecialchars(rtrim((string) ($_ENV['APP_PUBLIC_URL'] ?? 'https://app.controleonline.com'), '/'), ENT_QUOTES);
        $html = '<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="referrer" content="no-referrer"><title>' . htmlspecialchars($title) . '</title></head>'
            . '<body style="font-family:sans-serif;max-width:32rem;margin:4rem auto;padding:0 1rem;text-align:center">'
            . '<h1 style="font-size:1.4rem">' . htmlspecialchars($title) . '</h1><p>' . htmlspecialchars($message) . '</p>'
            . '<p><a href="' . $app . '">Voltar ao Controle Online</a></p>' . $extra . '</body></html>';

        return new Response($html, $status, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }
}
