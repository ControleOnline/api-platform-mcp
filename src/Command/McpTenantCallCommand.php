<?php

declare(strict_types=1);

namespace ControleOnline\Command;

use ControleOnline\Entity\People;
use ControleOnline\Entity\User;
use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\McpServerService;
use ControleOnline\Service\PeopleRoleService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Runs one read-only /mcp tool inside another tenant, in its own process (app-community#1784).
 * Input (stdin, JSON): domain, company_document, emails, documents, phones, tool, args.
 * The contact is matched in the tenant by e-mail, then CPF/CNPJ, then phone; the tool runs as his
 * user there (with that tenant's roles) and company_id becomes the tenant's id of the same CNPJ.
 * Output (stdout, JSON): {"ok": true, "text": ...} or {"ok": false, "error": ...}.
 */
#[AsCommand(name: 'mcp:tenant-call', description: 'Run a read-only MCP tool in another tenant as the matched contact')]
class McpTenantCallCommand extends Command
{
    public const READ_TOOLS = ['list_query_datasets', 'query_business_data'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly DatabaseSwitchService $switcher,
        private readonly RequestStack $requestStack,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly McpServerService $mcpServer,
        private readonly PeopleRoleService $roles,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $in = json_decode((string) stream_get_contents(STDIN), true);
        try {
            $output->writeln((string) json_encode(['ok' => true, 'text' => $this->runTool(is_array($in) ? $in : [])], JSON_UNESCAPED_UNICODE));
        } catch (\Throwable $e) {
            $output->writeln((string) json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE));
        }

        return Command::SUCCESS;
    }

    /** @param array<string, mixed> $in */
    private function runTool(array $in): string
    {
        $domain = strtolower(trim((string) ($in['domain'] ?? '')));
        $tool = (string) ($in['tool'] ?? '');
        if ($domain === '' || !in_array($tool, self::READ_TOOLS, true)) {
            throw new \InvalidArgumentException('Only read-only tools run in another tenant.');
        }
        $request = Request::create('https://' . $domain . '/mcp');
        $request->headers->set('app-domain', $domain);
        $this->requestStack->push($request);
        $this->switcher->switchDatabaseByDomain($domain);
        $db = $this->em->getConnection();

        $companyId = $db->fetchOne('SELECT people_id FROM document WHERE document = ? ORDER BY people_id LIMIT 1', [(string) ($in['company_document'] ?? '')]);
        if (!$companyId) {
            throw new \InvalidArgumentException('The company was not found in its own system.');
        }
        $peopleId = null;
        foreach ([
            ['SELECT e.people_id FROM email e JOIN people p ON p.id = e.people_id WHERE LOWER(e.email) = ? ORDER BY people_id LIMIT 1', (array) ($in['emails'] ?? [])],
            ['SELECT d.people_id FROM document d JOIN people p ON p.id = d.people_id WHERE d.document = ? ORDER BY d.people_id LIMIT 1', (array) ($in['documents'] ?? [])],
            ['SELECT f.people_id FROM phone f JOIN people p ON p.id = f.people_id WHERE CONCAT(f.ddd, f.phone) = ? ORDER BY people_id LIMIT 1', (array) ($in['phones'] ?? [])],
        ] as [$sql, $values]) {
            foreach ($values as $value) {
                $peopleId = $peopleId ?: ($db->fetchOne($sql, [(string) $value]) ?: null);
            }
        }
        $userId = $peopleId ? $db->fetchOne('SELECT id FROM users WHERE people_id = ? ORDER BY id LIMIT 1', [(int) $peopleId]) : null;
        $user = $userId ? $this->em->getRepository(User::class)->find((int) $userId) : null;
        $people = $user instanceof User ? $user->getPeople() : null;
        if (!$user instanceof User || !$people instanceof People || !$people->getEnabled()) {
            throw new \InvalidArgumentException('This contact has no login in the company\'s own system.');
        }
        $user->setResolvedRoles($this->roles->getGrantedRoles($people));
        $this->tokenStorage->setToken(new UsernamePasswordToken($user, 'mcp_tenant_call', $user->getRoles()));

        $args = is_array($in['args'] ?? null) ? $in['args'] : [];
        $args['company_id'] = (int) $companyId;
        $response = $this->mcpServer->handle([
            'jsonrpc' => '2.0', 'id' => 'tenant', 'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => $args],
        ]);
        if (isset($response['error'])) {
            throw new \RuntimeException((string) ($response['error']['message'] ?? 'MCP tool error'));
        }
        $texts = [];
        foreach ((array) ($response['result']['content'] ?? []) as $part) {
            $texts[] = (string) ($part['text'] ?? '');
        }

        return implode("\n", $texts);
    }
}
