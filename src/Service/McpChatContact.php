<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use ControleOnline\Entity\People;
use ControleOnline\Entity\Task;
use ControleOnline\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Who the customer of a conversation is (app-community#1768).
 *
 * - identified: the contact has a login or an active link with access to a company;
 * - pre_registered: only own data (e-mail / document) collected, waiting for the team to link a company;
 * - unknown: only what the channel gave (phone + profile name) -> the AI collects a pre-registration.
 *
 * Business data (read-only /mcp tools) runs as the contact's own user, so it has exactly the scope the
 * contact has when logged in. Only on a verified channel: WhatsApp numbers are confirmed by Meta, while an
 * e-mail sender can be forged.
 * Pre-registration never grants access: it fills the contact's own missing data and leaves a private note;
 * linking the contact to a company (and so to its data) stays a team decision.
 */
class McpChatContact
{
    public const DATA_TOOLS = ['list_my_companies', 'list_query_datasets', 'query_business_data'];
    public const REGISTER_TOOL = 'register_contact';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PeopleRoleService $roles,
        private readonly PeopleService $people,
        private readonly ?McpChatInstructions $instructions = null,
        private readonly ?McpChatAppIdentity $appIdentity = null,
    ) {
    }

    /**
     * @return array{id: int, name: string, status: string, has_login: bool, super_admin: bool, emails: list<string>, phones: list<string>,
     *   documents: list<string>, companies: list<array{id: int, name: string, link: string}>}|null
     */
    public function profile(Task $task): ?array
    {
        $client = $task->getClient();
        if (!$client instanceof People || !$client->getId()) {
            return null;
        }

        $companies = [];
        $app = McpChatAppIdentity::isApp($task);
        $roles = $app ? $this->appIdentity?->roles() : $this->roles;
        foreach ($roles?->getAccessibleLinksForPeople($client) ?? [] as $link) {
            $company = $link->getCompany();
            if ($company instanceof People && !isset($companies[$company->getId()])) {
                $companies[$company->getId()] = [
                    'id' => (int) $company->getId(),
                    'name' => trim((string) ($company->getAlias() ?: $company->getName())),
                    'link' => (string) $link->getLinkType(),
                ];
            }
        }
        $emails = [];
        foreach ($client->getEmail() ?? [] as $email) {
            $emails[] = (string) $email->getEmail();
        }
        $phones = [];
        foreach ($client->getPhone() ?? [] as $phone) {
            $phones[] = '+' . $phone->getDdi() . ' ' . $phone->getDdd() . ' ' . $phone->getPhone();
        }
        $documents = [];
        foreach ($client->getDocument() ?? [] as $document) {
            $documents[] = $document->getDocumentType()->getDocumentType() . ' ' . $document->getDocument();
        }
        $hasLogin = $this->user($client) !== null;

        return [
            'id' => (int) $client->getId(),
            'name' => trim((string) $client->getName()),
            'status' => self::status($hasLogin, $companies !== [], $emails !== [] || $documents !== []),
            'has_login' => $hasLogin,
            // Platform super admin (owner of the main company): any company's data, app-community#1778.
            'super_admin' => !$app && $hasLogin && $this->roles->isSuperAdmin($client),
            'emails' => $emails,
            'phones' => $phones,
            'documents' => $documents,
            'companies' => array_values($companies),
        ];
    }

    public static function status(bool $hasLogin, bool $hasCompanies, bool $hasOwnData): string
    {
        if ($hasLogin || $hasCompanies) {
            return 'identified';
        }

        return $hasOwnData ? 'pre_registered' : 'unknown';
    }

    /** WhatsApp (destination is a number confirmed by Meta); not e-mail, whose sender can be forged. */
    public static function verifiedChannel(Task $task): bool
    {
        if (McpChatAppIdentity::isApp($task)) {
            return false;
        }
        $phone = false;
        foreach ((array) $task->getAnnounce(true) as $destination) {
            if (!is_string($destination) || str_starts_with($destination, TaskInterationService::CONNECTION_MARKER)) {
                continue;
            }
            if (str_contains($destination, '@')) {
                return false;
            }
            $phone = $phone || preg_match('/^\+?\d{8,15}$/', $destination) === 1;
        }

        return $phone;
    }

    public function selectedCompany(): ?int
    {
        return $this->appIdentity?->selectedCompany();
    }

    /** The user the read-only /mcp tools run as: the contact's own login, with companies, on a verified channel. */
    public function dataUser(Task $task): ?User
    {
        $client = $task->getClient();
        if (McpChatAppIdentity::isApp($task)) {
            return $this->appIdentity?->current($task);
        }
        if (!$client instanceof People || !self::verifiedChannel($task)) {
            return null;
        }
        $user = $this->user($client);
        if ($user === null || $this->roles->getAccessibleCompaniesForPeople($client) === []) {
            return null;
        }

        return $user;
    }

    /**
     * The platform's super admin talking on a verified channel with his own login: he gets the admin tools
     * (McpChatAdminTools, app-community#1779 / #1780). Null for everyone else.
     */
    public function superAdmin(Task $task): ?People
    {
        $client = $task->getClient();
        if (McpChatAppIdentity::isApp($task) || !$client instanceof People || $this->dataUser($task) === null) {
            return null;
        }

        return $this->roles->isSuperAdmin($client) ? $client : null;
    }

    /** Context block for the system prompt. */
    public function prompt(Task $task): string
    {
        if (McpChatAppIdentity::isApp($task)) {
            if ($this->dataUser($task) === null) {
                return 'Solicitação pelo aplicativo. Sem acesso confirmado a empresas nesta sessão. Não peça pré-cadastro, documentos ou e-mail. Não informe dados de empresas.';
            }
            $companies = $this->profile($task)['companies'] ?? [];
            $names = array_map(static fn (array $c): string => "{$c['name']} (company_id {$c['id']})", $companies);
            return 'Solicitante autenticado no aplicativo. Não repita identificação ou pré-cadastro. Empresas acessíveis: '
                . implode(', ', $names) . '. Se houver ambiguidade, pergunte qual empresa antes de consultar. '
                . 'Use apenas list_my_companies, list_query_datasets e query_business_data para dados reais. '
                . 'Se faltar permissão, filtro ou disponibilidade, explique a limitação específica. '
                . 'Vendas não têm filtro por meio de pagamento. Nunca apresente o total geral como vendas por Pix.';
        }
        $profile = $this->profile($task);
        if ($profile === null) {
            return 'Contato: não identificado (o chamado não tem cliente).';
        }
        $texts = $this->instructions?->texts($task->getProvider()) ?? McpChatInstructions::defaults();

        return self::describe($profile, $this->dataUser($task) !== null, self::verifiedChannel($task), $texts);
    }

    /**
     * The contact's record (data) plus the instructions of its situation (editable, McpChatInstructions).
     *
     * @param array<string, mixed> $profile
     * @param array<string, string>|null $texts
     */
    public static function describe(array $profile, bool $dataAccess, bool $verified, ?array $texts = null): string
    {
        $texts ??= McpChatInstructions::defaults();
        $lines = ["Contato (people_id {$profile['id']}): " . ($profile['name'] !== '' ? $profile['name'] : 'sem nome') . '.'];
        foreach (['emails' => 'E-mails', 'phones' => 'Telefones', 'documents' => 'Documentos'] as $key => $label) {
            if ($profile[$key] !== []) {
                $lines[] = $label . ': ' . implode(', ', $profile[$key]) . '.';
            }
        }
        if ($profile['companies'] !== []) {
            $lines[] = 'Empresas que o contato acessa: ' . implode('; ', array_map(
                static fn (array $c): string => "{$c['name']} (company_id {$c['id']}, {$c['link']})",
                $profile['companies'],
            )) . '.';
        }
        $lines[] = 'Login no sistema: ' . ($profile['has_login'] ? 'sim' : 'não') . '.';
        if (!empty($profile['super_admin'])) {
            $lines[] = $texts['contact.super_admin'];
        }

        $lines[] = match ($profile['status']) {
            'identified' => $texts['contact.identified'],
            'pre_registered' => $texts['contact.pre_registered'],
            default => $texts['contact.unknown'],
        };

        if ($dataAccess) {
            $lines[] = McpChatInstructions::fill($texts['contact.data'], ['ferramentas' => implode(', ', self::DATA_TOOLS)]);
        } elseif ($profile['status'] === 'identified') {
            $lines[] = $verified ? $texts['contact.no_data'] : $texts['contact.unverified'];
        }

        return implode("\n", $lines);
    }

    /**
     * Pre-registration: fills the contact's own missing data; conflicts and company data go to a private note.
     *
     * @param array<string, mixed> $args name, email, company, document
     * @return array{saved: list<string>, notes: list<string>}
     */
    public function register(Task $task, array $args): array
    {
        $client = $task->getClient();
        if (!$client instanceof People) {
            throw new \InvalidArgumentException('This ticket has no contact to register.');
        }
        $profile = $this->profile($task);
        $saved = [];
        $notes = [];

        $name = self::clean($args['name'] ?? null, 100);
        if ($name !== '') {
            $notes[] = "Nome: {$name}";
            // Never rename someone already identified from a chat message.
            if (($profile['status'] ?? 'unknown') !== 'identified' && $name !== $client->getName()) {
                $client->setName($name);
                $saved[] = 'name';
            }
        }

        $email = mb_strtolower(self::clean($args['email'] ?? null, 150));
        if ($email !== '') {
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new \InvalidArgumentException('Invalid e-mail: ask the contact again.');
            }
            $owner = $this->people->getEmail($email)?->getPeople();
            if ($owner instanceof People && $owner->getId() !== $client->getId()) {
                $notes[] = "E-mail: {$email} — JÁ É de outro cadastro: {$owner->getName()} (#{$owner->getId()}). Confirmar se é a mesma pessoa antes de unir";
            } else {
                if (!$owner instanceof People) {
                    $this->people->addEmail($client, $email);
                    $saved[] = 'email';
                }
                $notes[] = "E-mail: {$email}";
            }
        }

        $document = preg_replace('/\D+/', '', (string) ($args['document'] ?? '')) ?? '';
        if ($document !== '') {
            if (!in_array(strlen($document), [11, 14], true)) {
                throw new \InvalidArgumentException('Document must be a CPF (11 digits) or CNPJ (14 digits): ask the contact again.');
            }
            $owner = $this->people->getDocument($document)?->getPeople();
            if (strlen($document) === 11) {
                if ($owner instanceof People && $owner->getId() !== $client->getId()) {
                    $notes[] = "CPF: {$document} — JÁ É de outro cadastro: {$owner->getName()} (#{$owner->getId()})";
                } else {
                    if (!$owner instanceof People) {
                        $this->people->addDocument($client, $document);
                        $saved[] = 'cpf';
                    }
                    $notes[] = "CPF: {$document}";
                }
            } else {
                // A company: never linked automatically (that would grant access to its data).
                $notes[] = "CNPJ: {$document}" . ($owner instanceof People
                    ? " — empresa cadastrada: {$owner->getName()} (#{$owner->getId()}). Vincular o contato a ela libera o acesso"
                    : ' — empresa ainda não cadastrada');
            }
        }

        $company = self::clean($args['company'] ?? null, 150);
        if ($company !== '') {
            $notes[] = "Empresa: {$company}";
        }

        if ($saved !== []) {
            $this->em->flush();
        }

        return ['saved' => $saved, 'notes' => $notes];
    }

    private function user(People $people): ?User
    {
        foreach ($people->getUser() ?? [] as $user) {
            if ($user instanceof User) {
                return $user;
            }
        }

        return null;
    }

    private static function clean(mixed $value, int $max): string
    {
        return mb_substr(trim(preg_replace('/\s+/u', ' ', (string) $value) ?? ''), 0, $max);
    }
}
