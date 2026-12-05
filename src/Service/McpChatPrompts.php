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
            $client = trim((string) $task->getClient()?->getName());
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
        }

        // Models do not know today's date; without it "this month" resolves to their training cutoff.
        $now = new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo'));
        $base .= "\nHoje é " . $now->format('Y-m-d (l)') . ', fuso America/Sao_Paulo. '
            . 'Resolva datas relativas ("este mês", "ontem") a partir dela.';

        return trim($custom) !== '' ? $base . "\n\nInstruções da empresa:\n" . trim($custom) : $base;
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
            if ($authorId === $clientId && $clientId > 0) {
                $role = 'user';
                $content = $body;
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
