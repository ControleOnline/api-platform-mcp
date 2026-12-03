<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use ControleOnline\Command\McpTenantCallCommand;
use ControleOnline\Entity\Config;
use ControleOnline\Entity\People;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Process\Process;

/**
 * Data of a company that runs its own tenant (app-community#1784), e.g. Gyros (gyros_erp,
 * app.gyrosgreekbbq.com.br): the AI's read-only /mcp query about it runs in that tenant, as the
 * contact's own user there and with that tenant's permissions.
 * - Which tenant: config "tenant-domain" of the company in the home tenant.
 * - Who and which company: matched in the tenant by e-mail / CPF-CNPJ / phone and by the company's
 *   CNPJ (ids differ between databases), by the mcp:tenant-call command.
 * The query runs in a separate process (bin/console mcp:tenant-call), so the AI process never switches
 * its own database and no credential is handled. Every cross-tenant query is logged.
 */
class McpChatTenantBridge
{
    public const CONFIG_KEY = 'tenant-domain';

    /** @var callable(array<string, mixed>): array<string, mixed> */
    private $runner;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly string $projectDir = '',
        ?callable $runner = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
        $this->runner = $runner ?? $this->runCommand(...);
    }

    /** The tenant domain of a company of the home tenant, or null when its data lives here. */
    public function tenantDomain(int $companyId): ?string
    {
        $company = $companyId > 0 ? $this->em->getRepository(People::class)->find($companyId) : null;
        if (!$company instanceof People) {
            return null;
        }
        $config = $this->em->getRepository(Config::class)->findOneBy(['people' => $company, 'configKey' => self::CONFIG_KEY]);
        $domain = $config ? trim((string) $config->getConfigValue(), " \"'") : '';

        return preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/i', $domain) === 1 ? strtolower($domain) : null;
    }

    /** @param array<string, mixed> $args */
    public function call(string $tenantDomain, People $contact, int $homeCompanyId, string $tool, array $args): string
    {
        if (!in_array($tool, McpTenantCallCommand::READ_TOOLS, true)) {
            throw new \InvalidArgumentException('Only read-only queries reach the company\'s own system.');
        }
        $db = $this->em->getConnection();
        $digits = static fn (array $values): array => array_values(array_filter(array_map(static fn ($v) => preg_replace('/\D+/', '', (string) $v) ?? '', $values)));
        $companyDocument = $digits($db->fetchFirstColumn('SELECT document FROM document WHERE people_id = ?', [$homeCompanyId]))[0] ?? null;
        if ($companyDocument === null) {
            throw new \InvalidArgumentException('The company has no CNPJ to find it in its own system.');
        }
        $contactId = (int) $contact->getId();
        $result = ($this->runner)([
            'domain' => $tenantDomain,
            'company_document' => $companyDocument,
            'emails' => array_values(array_filter(array_map('strtolower', $db->fetchFirstColumn('SELECT email FROM email WHERE people_id = ?', [$contactId])))),
            'documents' => $digits($db->fetchFirstColumn('SELECT document FROM document WHERE people_id = ?', [$contactId])),
            'phones' => array_values(array_filter($db->fetchFirstColumn('SELECT CONCAT(ddd, phone) FROM phone WHERE people_id = ?', [$contactId]))),
            'tool' => $tool,
            'args' => $args,
        ]);
        $this->logger?->info('McpChat cross-tenant query', ['tenant' => $tenantDomain, 'contact' => $contactId, 'homeCompany' => $homeCompanyId, 'tool' => $tool, 'ok' => !empty($result['ok'])]);
        if (empty($result['ok'])) {
            throw new \RuntimeException('Company\'s own system: ' . (string) ($result['error'] ?? 'no answer'));
        }

        return '[Dados do sistema próprio da empresa: ' . $tenantDomain . "]\n" . (string) ($result['text'] ?? '');
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    private function runCommand(array $input): array
    {
        $console = rtrim($this->projectDir, '/\\') . '/bin/console';
        $process = new Process([PHP_BINARY, $console, 'mcp:tenant-call', '--env=prod', '--no-debug'], $this->projectDir ?: null);
        $process->setInput((string) json_encode($input, JSON_UNESCAPED_UNICODE));
        $process->setTimeout(90);
        $process->run();
        foreach (array_reverse(explode("\n", trim($process->getOutput()))) as $line) {
            $decoded = json_decode(trim($line), true);
            if (is_array($decoded) && array_key_exists('ok', $decoded)) {
                return $decoded;
            }
        }

        return ['ok' => false, 'error' => 'tenant query failed (exit ' . $process->getExitCode() . ')'];
    }
}
