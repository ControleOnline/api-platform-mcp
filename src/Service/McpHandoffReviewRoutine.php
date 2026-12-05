<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use ControleOnline\Entity\People;
use ControleOnline\Entity\Task;
use ControleOnline\Entity\TaskInteration;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Weekly review of the conversations the AI handed to a person (ControleOnline/app-community#1818).
 *
 * Takes the tasks with tasks.human_handoff_at in the last 7 days, asks the AI of the main company which wiki
 * articles should be created or improved and what the AI itself should do better, and opens one GitHub issue
 * for each list (app-community). Enabled and scheduled like the other maintenance routines (maintenance-routines
 * config of the main company, e.g. "0 9 * * 1"), run by app:maintenance:run.
 */
class McpHandoffReviewRoutine implements MaintenanceRoutineInterface
{
    public const KEY = 'ai_handoff_review';
    private const DAYS = 7;
    private const MAX_TASKS = 40;
    private const MAX_MESSAGES = 30;
    private const MAX_PER_TASK = 3000;
    private const SYSTEM = 'Você analisa atendimentos que a IA da plataforma Controle Online não conseguiu resolver sozinha e '
        . 'passou para um analista humano. Para cada chamado você recebe o título e as mensagens. Descubra por que a IA '
        . 'precisou de uma pessoa e proponha: (1) artigos da wiki de ajuda (ajuda.controleonline.com) a criar ou melhorar, '
        . 'para que a IA e os clientes encontrem a resposta sozinhos; (2) melhorias na própria IA (instruções, ferramentas, '
        . 'dados que faltaram, erros de comportamento). Agrupe pedidos parecidos, cite os números dos chamados e não invente '
        . 'fatos que não estejam nas conversas. Responda SOMENTE com JSON no formato '
        . '{"wiki":[{"title":"...","action":"create|improve","reason":"...","tasks":[1,2]}],'
        . '"ai":[{"title":"...","reason":"...","tasks":[3]}]}. Listas vazias quando não houver nada.';

    /** @var callable(string, string, array<string, mixed>): array{status: int, body: array<string, mixed>} */
    private $github;

    /** @var array{manager: string, settings: array<string, string>}|null ticket manager of the current run */
    private ?array $target = null;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly McpChatProviderConfig $providers,
        private readonly McpChatLlmClient $llm,
        private readonly PeopleRoleService $peopleRole,
        ?callable $github = null,
        private readonly ?McpTicketManager $ticketManager = null,
    ) {
        $this->github = $github ?? McpChatAdminTools::githubRequest(...);
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function title(): string
    {
        return 'Revisão semanal da IA';
    }

    public function description(): string
    {
        return 'Analisa os chamados que a IA passou para um humano nos últimos 7 dias e abre tasks no GitHub com os '
            . 'artigos da wiki e as melhorias da IA sugeridos.';
    }

    public function run(): array
    {
        if (!method_exists(Task::class, 'getHumanHandoffAt')) {
            return ['message' => 'controleonline/tasks sem human_handoff_at: atualize o pacote.'];
        }
        $since = new \DateTime('-' . self::DAYS . ' days');
        $tasks = $this->em->createQueryBuilder()->select('t')->from(Task::class, 't')
            ->where('t.humanHandoffAt >= :since')->setParameter('since', $since)
            ->orderBy('t.humanHandoffAt', 'DESC')->setMaxResults(self::MAX_TASKS)
            ->getQuery()->getResult();
        if ($tasks === []) {
            return ['tasks' => 0, 'issues' => []];
        }
        $company = $this->peopleRole->getMainCompany();
        // Ticket manager of the main company (app-community#1819); without one, the platform GitHub.
        $this->target = $this->ticketManager?->configured($company);
        if ($this->target === null && !McpChatAdminTools::githubEnabled()) {
            return ['tasks' => count($tasks), 'message' => 'Nenhum gerenciador de chamados configurado: nada foi aberto.'];
        }
        $candidates = $this->providers->candidates($company, null);
        if ($candidates === []) {
            return ['tasks' => count($tasks), 'message' => 'Nenhuma IA configurada na empresa principal.'];
        }
        [$provider, $config] = $candidates[0];
        $answer = $this->llm->run($provider, $config, self::SYSTEM, [['role' => 'user', 'content' => $this->material($tasks)]], [],
            static fn () => throw new \LogicException('No tools in the weekly review.'));
        $review = self::parse($answer);
        $period = $since->format('d/m') . ' a ' . (new \DateTime())->format('d/m/Y');
        $issues = [];
        if ($review['wiki'] !== []) {
            $issues[] = $this->openIssue("Wiki: artigos para criar ou melhorar (chamados de {$period})", self::wikiBody($review['wiki'], count($tasks)));
        }
        if ($review['ai'] !== []) {
            $issues[] = $this->openIssue("IA: melhorias sugeridas pelos chamados com humano ({$period})", self::aiBody($review['ai'], count($tasks)));
        }

        return ['tasks' => count($tasks), 'wiki' => count($review['wiki']), 'ai' => count($review['ai']), 'issues' => $issues];
    }

    /** @param list<Task> $tasks */
    private function material(array $tasks): string
    {
        $out = [];
        foreach ($tasks as $task) {
            $lines = ['## Chamado #' . $task->getId() . ' (' . $task->getType() . '): ' . $task->getName()];
            $rows = $this->em->getRepository(TaskInteration::class)->findBy(['task' => $task], ['id' => 'ASC'], self::MAX_MESSAGES);
            foreach ($rows as $row) {
                $body = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $row->getBody())) ?? '');
                if ($body === '') {
                    continue;
                }
                $by = $row->getRegisteredBy();
                $who = $by instanceof People ? trim((string) ($by->getAlias() ?: $by->getName())) : '?';
                $lines[] = ($row->getVisibility() === 'private' ? '[nota interna] ' : '') . $who . ': ' . mb_substr($body, 0, 400);
            }
            $out[] = mb_substr(implode("\n", $lines), 0, self::MAX_PER_TASK);
        }

        return implode("\n\n", $out);
    }

    /** @return array{wiki: list<array<string, mixed>>, ai: list<array<string, mixed>>} */
    public static function parse(string $answer): array
    {
        $json = trim((string) preg_replace('/^```(?:json)?|```$/m', '', trim($answer)));
        $start = strpos($json, '{');
        $end = strrpos($json, '}');
        $data = $start !== false && $end !== false ? json_decode(substr($json, $start, $end - $start + 1), true) : null;
        if (!is_array($data)) {
            throw new \RuntimeException('The AI did not answer the weekly review with JSON.');
        }
        $list = static fn (mixed $items): array => array_values(array_filter(is_array($items) ? $items : [],
            static fn ($i): bool => is_array($i) && trim((string) ($i['title'] ?? '')) !== ''));

        return ['wiki' => $list($data['wiki'] ?? []), 'ai' => $list($data['ai'] ?? [])];
    }

    /** @param list<array<string, mixed>> $items */
    public static function wikiBody(array $items, int $tasks): string
    {
        $lines = ["Revisão semanal dos {$tasks} chamados que a IA passou para um analista (app-community#1818).", '',
            'Artigos da wiki (ajuda.controleonline.com) para a IA e os clientes acharem a resposta sozinhos:', ''];
        foreach ($items as $item) {
            $action = ($item['action'] ?? '') === 'improve' ? 'Melhorar' : 'Criar';
            $lines[] = "- [ ] **{$action}: " . trim((string) $item['title']) . '**: ' . trim((string) ($item['reason'] ?? '')) . self::refs($item);
        }

        return implode("\n", $lines);
    }

    /** @param list<array<string, mixed>> $items */
    public static function aiBody(array $items, int $tasks): string
    {
        $lines = ["Revisão semanal dos {$tasks} chamados que a IA passou para um analista (app-community#1818).", '',
            'Melhorias na IA (instruções, ferramentas, dados que faltaram):', ''];
        foreach ($items as $item) {
            $lines[] = '- [ ] **' . trim((string) $item['title']) . '**: ' . trim((string) ($item['reason'] ?? '')) . self::refs($item);
        }

        return implode("\n", $lines);
    }

    private static function refs(array $item): string
    {
        $ids = array_values(array_filter(array_map('intval', is_array($item['tasks'] ?? null) ? $item['tasks'] : [])));

        return $ids === [] ? '' : ' (chamados ' . implode(', ', array_map('strval', $ids)) . ')';
    }

    private function openIssue(string $title, string $body): string
    {
        if ($this->target !== null) {
            return $this->ticketManager->create($this->target, $title, $body)['url'];
        }
        $response = ($this->github)('POST', '/repos/ControleOnline/' . McpChatAdminTools::DEFAULT_REPO . '/issues', ['title' => $title, 'body' => $body]);
        if ($response['status'] !== 201) {
            throw new \RuntimeException('GitHub did not create the weekly review issue (HTTP ' . $response['status'] . ').');
        }

        return (string) ($response['body']['html_url'] ?? '');
    }
}
