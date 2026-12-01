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
    ) {
    }

    /**
     * @return array{id: int, name: string, status: string, has_login: bool, emails: list<string>, phones: list<string>,
     *   documents: list<string>, companies: list<array{id: int, name: string, link: string}>}|null
     */
    public function profile(Task $task): ?array
    {
        $client = $task->getClient();
        if (!$client instanceof People || !$client->getId()) {
            return null;
        }

        $companies = [];
        foreach ($this->roles->getAccessibleLinksForPeople($client) as $link) {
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

    /** The user the read-only /mcp tools run as: the contact's own login, with companies, on a verified channel. */
    public function dataUser(Task $task): ?User
    {
        $client = $task->getClient();
        if (!$client instanceof People || !self::verifiedChannel($task)) {
            return null;
        }
        $user = $this->user($client);
        if ($user === null || $this->roles->getAccessibleCompaniesForPeople($client) === []) {
            return null;
        }

        return $user;
    }

    /** Context block for the system prompt. */
    public function prompt(Task $task): string
    {
        $profile = $this->profile($task);
        if ($profile === null) {
            return 'Contact: not identified (no customer on this ticket).';
        }

        return self::describe($profile, $this->dataUser($task) !== null, self::verifiedChannel($task));
    }

    /** @param array<string, mixed> $profile */
    public static function describe(array $profile, bool $dataAccess, bool $verified): string
    {
        $lines = ["Contact (people_id {$profile['id']}): " . ($profile['name'] !== '' ? $profile['name'] : 'no name') . '.'];
        foreach (['emails' => 'E-mails', 'phones' => 'Phones', 'documents' => 'Documents'] as $key => $label) {
            if ($profile[$key] !== []) {
                $lines[] = $label . ': ' . implode(', ', $profile[$key]) . '.';
            }
        }
        if ($profile['companies'] !== []) {
            $lines[] = 'Companies this contact can access: ' . implode('; ', array_map(
                static fn (array $c): string => "{$c['name']} (company_id {$c['id']}, {$c['link']})",
                $profile['companies'],
            )) . '.';
        }
        $lines[] = 'Login in the system: ' . ($profile['has_login'] ? 'yes' : 'no') . '.';

        $lines[] = match ($profile['status']) {
            'identified' => 'Status: IDENTIFIED. Greet the contact by name and use what you know; do not ask again for data you already have.',
            'pre_registered' => 'Status: PRE-REGISTERED, waiting for the team to link a company. Complete missing data with '
                . self::REGISTER_TOOL . ' if needed; you cannot see company data yet.',
            default => 'Status: NOT IDENTIFIED. Before going deep into the request, politely collect a pre-registration: full '
                . 'name, e-mail, company name and CNPJ (or CPF). Save it with ' . self::REGISTER_TOOL . ' as soon as you have '
                . 'it (partial data is fine, call again to complete). Never promise access: the team validates the company.',
        };

        if ($dataAccess) {
            $lines[] = 'You can answer with real data of the companies above using ' . implode(', ', self::DATA_TOOLS)
                . ' (read-only, with the same permissions the contact has when logged in). Query before stating any number; '
                . 'if a query is denied or empty, say so plainly. Never talk about other companies. '
                . 'Questions about the data of these companies are yours to answer: an empty period is an answer too (say '
                . 'so and offer the periods that have data, e.g. querying without dates grouped by month). Do not hand off '
                . 'just because a period is empty or a grouping is not supported; group it yourself from the rows. Hand '
                . 'off only for what the data cannot solve (a bug, an access problem, a change only a person can make) '
                . 'or when the contact asks for a person.';
        } elseif ($profile['status'] === 'identified') {
            $lines[] = $verified
                ? 'You cannot query company data for this contact (no login with company access): never invent figures.'
                : 'This channel is not verified (e-mail), so company data is not available here: never invent figures; '
                    . 'for data questions, suggest WhatsApp or the system, or hand off to a person.';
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
