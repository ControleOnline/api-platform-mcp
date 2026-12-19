<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use ControleOnline\Entity\People;
use ControleOnline\Entity\Task;
use ControleOnline\Entity\TaskInteration;

/**
 * System prompts and conversation history for the chat channels.
 */
class McpChatPrompts
{
    public function __construct(
        private readonly ?McpChatInstructions $instructions = null,
        private readonly ?McpChatToolbox $toolbox = null,
    ) {
    }

    /**
     * Texts come from McpChatInstructions (defaults or what the company changed in the agents configuration,
     * app-community#1771); the system fills the markers and appends the contact, the date and the
     * provider's company instructions.
     */
    public function system(string $channel, string $trigger, People $company, Task $task, string $custom, string $contact = '', string $aiName = ''): string
    {
        $texts = $this->instructions?->texts($task->getProvider() ?? $company) ?? McpChatInstructions::defaults();
        $companyLabel = trim((string) ($company->getAlias() ?: $company->getName())) . ' (company_id ' . $company->getId() . ')';

        if ($channel === McpChatToolbox::CHANNEL_WEB) {
            $base = McpChatInstructions::fill($texts['web'], ['empresa' => $companyLabel]);
        } else {
            // A company (PJ) is never greeted as if it were the person writing ("Olá, Controle!", #171).
            $clientPeople = $task->getClient();
            $client = $clientPeople !== null && strtoupper((string) $clientPeople->getPeopleType()) === 'J'
                ? ''
                : self::firstName((string) $clientPeople?->getName());
            $base = McpChatInstructions::fill($texts['customer'], [
                'empresa' => $companyLabel,
                'nome_ia' => trim($aiName) !== '' ? trim($aiName) : 'o assistente virtual',
                'cliente' => $client !== '' ? $client : '(nome ainda não informado)',
                'chamado' => (string) $task->getName(),
                'tipo' => (string) $task->getType(),
                'objetivo' => $texts['goal.' . $task->getType()] ?? $texts['goal.ia'],
            ]);
            // Who the contact is and what the AI may look up for them (app-community#1768).
            if (trim($contact) !== '') {
                $base .= "\n" . trim($contact);
            }
            if ($this->toolbox?->knowledgeCompany($task) !== null) {
                $base .= "
" . $texts['knowledge'];
            }
            if ($trigger === 'assign') {
                $base .= "\n" . $texts['assign'];
            }
            // Fixed rules, not editable per company: they fix answers seen in production (#171).
            $base .= "\n" . self::CUSTOMER_RULES;
        }

        // Models do not know today's date; without it "this month" resolves to their training cutoff.
        $now = new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo'));
        $base .= "\nHoje é " . $now->format('Y-m-d (l)') . ', fuso America/Sao_Paulo. '
            . 'Resolva datas relativas ("este mês", "ontem") a partir dela.';

        return trim($custom) !== '' ? $base . "\n\nInstruções da empresa:\n" . trim($custom) : $base;
    }

    /**
     * The AI put on a ticket where the customer already wrote (e.g. opened in the app) answers what they asked:
     * it is not a first contact, so the "assign" trigger becomes a normal customer turn.
     *
     * @param list<TaskInteration> $rows
     */
    public static function effectiveTrigger(string $trigger, array $rows, Task $task): string
    {
        $clientId = (int) $task->getClient()?->getId();
        if ($trigger !== 'assign' || $clientId <= 0) {
            return $trigger;
        }
        foreach ($rows as $row) {
            if ($row->getVisibility() === 'public' && (int) $row->getRegisteredBy()?->getId() === $clientId && trim((string) $row->getBody()) !== '') {
                return 'customer';
            }
        }

        return $trigger;
    }

    public const CUSTOMER_RULES = 'Regras fixas: responda já nesta mensagem à pergunta ou ao pedido do cliente; nunca responda só '
        . 'com uma saudação ("Olá! Como posso ajudar?") quando ele já disse o que quer. Escreva só em português do Brasil, '
        . 'sem palavras ou frases em inglês, a menos que o cliente escreva inteiro em outro idioma. Cumprimente pelo primeiro '
        . 'nome da pessoa; se ele não for conhecido, cumprimente sem nome e nunca use o nome da empresa como nome do cliente.';

    /** First name of a person ("Maria Souza" → "Maria"); empty when unknown. */
    public static function firstName(string $name): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');

        return $name === '' ? '' : explode(' ', $name)[0];
    }

    /**
     * Models sometimes copy the history labels ("[Interno — X respondeu ao cliente] ...") into their own
     * answer, which would reach the customer: they are removed from the start of the reply.
     */
    public static function cleanAnswer(string $answer): string
    {
        $clean = preg_replace('/^\s*(?:\[Interno[^\]]*\]\s*)+/u', '', $answer) ?? $answer;

        return trim($clean) !== '' ? trim($clean) : trim($answer);
    }

    /**
     * The company and its AI people (e.g. "Assistente de Suporte IA", $assistantIds) are "assistant";
     * everyone else is "user". In customer conversations, employee
     * messages and private notes are labelled [Interno] so the model never mistakes them for the customer.
     *
     * @param list<TaskInteration> $rows oldest first
     * @return list<array{role: string, content: string}>
     */
    public function history(array $rows, People $company, Task $task, string $channel, array $assistantIds = []): array
    {
        $assistantIds = array_map('intval', [...$assistantIds, (int) $company->getId()]);
        $clientId = (int) $task->getClient()?->getId();
        $history = [];
        foreach ($rows as $row) {
            $body = trim((string) $row->getBody());
            if ($body === '') {
                continue;
            }
            $authorId = (int) $row->getRegisteredBy()?->getId();
            $private = $row->getVisibility() !== 'public';

            // The client always speaks as the user, even when the client is the company itself (its own number
            // writing in, app-community#1827): otherwise the question is taken as the AI's and dropped.
            if ($authorId === $clientId && $clientId > 0 && !($private && $channel === McpChatToolbox::CHANNEL_CUSTOMER)) {
                $role = 'user';
                $content = $body;
            } elseif ($authorId === $clientId && $clientId > 0) {
                // A private note is never the customer speaking, even when its author is the client's own people
                // (an employee who is also the ticket's client clicking "Acionar IA"): otherwise "[Instruções para a IA]
                // Fazer o primeiro contato." becomes the customer's last message (Lave-Go ticket 1).
                $role = 'user';
                $content = "[Interno — nota] {$body}";
            } elseif (in_array($authorId, $assistantIds, true)) {
                $role = 'assistant';
                $content = $channel === McpChatToolbox::CHANNEL_CUSTOMER && $private ? "[Interno — nota] {$body}" : $body;
            } elseif ($channel === McpChatToolbox::CHANNEL_WEB || $authorId === $clientId) {
                $role = 'user';
                $content = $body;
            } else {
                $role = 'user';
                $who = trim((string) $row->getRegisteredBy()?->getName());
                $content = $private
                    ? "[Interno — {$who}] {$body}"
                    : "[Interno — {$who} respondeu ao cliente] {$body}";
            }
            $history[] = ['role' => $role, 'content' => $content];
        }
        // Providers expect the conversation to start with the user.
        while ($history !== [] && $history[0]['role'] === 'assistant') {
            array_shift($history);
        }
        // ...and to end with the user (current models reject an assistant prefill).
        if ($history === [] || $history[array_key_last($history)]['role'] === 'assistant') {
            $history[] = ['role' => 'user', 'content' => $history === [] ? '[Interno] Inicie o atendimento.' : '[Interno] Continue o atendimento.'];
        }

        return $history;
    }
}
