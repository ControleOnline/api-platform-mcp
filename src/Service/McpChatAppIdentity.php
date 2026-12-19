<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use ControleOnline\Entity\People;
use ControleOnline\Entity\Task;
use ControleOnline\Entity\TaskInteration;
use ControleOnline\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/** Server-issued interaction identity. Neither the ticket fields nor the queue caller prove a login. */
final class McpChatAppIdentity
{
    public const SCOPE = 'mcp_app_request';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TokenStorageInterface $tokens,
        private readonly DomainService $domain,
        private readonly string $secret,
    ) {
    }

    public static function isApp(Task $task): bool
    {
        return in_array(McpChatTickets::VIA_APP, (array) $task->getAnnounce(true), true);
    }

    /** The channel message id is read-only on the interaction API. Sign after the first flush. */
    public function stamp(TaskInteration $row): void
    {
        $user = $this->tokens->getToken()?->getUser();
        if ($user instanceof User && $this->matches($row, $user)) {
            $row->setExternalId($this->proof($row, $user));
        }
    }

    public function requester(Task $task, int $interactionId, bool $manual, ?TaskInteration &$verified = null): ?User
    {
        $verified = null;
        if (!$manual && $interactionId <= 0) {
            return null;
        }
        // A manual assignment has no customer interaction id. Never use its private note or analyst.
        $row = $this->em->getRepository(TaskInteration::class)->findOneBy(
            ['task' => $task, 'registeredBy' => $task->getClient(), 'visibility' => 'public'],
            ['id' => 'DESC']
        );
        if (!$row instanceof TaskInteration || $row->getTask() !== $task
            || (!$manual && (int) $row->getId() !== $interactionId)
            || !preg_match('/^app:([1-9][0-9]*):[a-f0-9]{64}$/D', (string) $row->getExternalId(), $parts)) {
            return null;
        }
        $user = $this->em->getRepository(User::class)->find((int) $parts[1]);
        if (!$user instanceof User || !$this->matches($row, $user)
            || !hash_equals($this->proof($row, $user), $row->getExternalId())) {
            return null;
        }

        $verified = $row;
        $user->setResolvedRoles($this->roles()->getGrantedRoles($user->getPeople()));
        return $user;
    }

    private function matches(TaskInteration $row, User $user): bool
    {
        $task = $row->getTask();
        $client = $user->getPeople();
        return $this->secret !== '' && $user->getId() && $row->getId() && $task instanceof Task
            && $task->getId() && $task->getAnnounce(true) === [McpChatTickets::VIA_APP]
            && in_array($task->getType(), McpChatTickets::TYPES, true)
            && $row->getVisibility() === 'public' && $client->getEnabled()
            && $client === $row->getRegisteredBy() && $client === $task->getClient()
            && $client === $task->getRegisteredBy()
            && $task->getProvider() instanceof People
            && $task->getProvider() === $this->domain->getPeopleDomain()->getPeople();
    }

    private function proof(TaskInteration $row, User $user): string
    {
        $task = $row->getTask();
        $payload = json_encode(['mcp-app-v1', $this->em->getConnection()->getDatabase(),
            $task->getProvider()->getId(), $task->getId(), $row->getId(), $user->getId(),
            $user->getPeople()->getId(), $row->getBody(), $row->getFile()?->getId()], JSON_THROW_ON_ERROR);

        return 'app:' . $user->getId() . ':' . hash_hmac('sha256', $payload, $this->secret);
    }

    /** Worker processes can outlive a membership. Do not reuse the previous job's role caches. */
    public function roles(): PeopleRoleService
    {
        return new PeopleRoleService($this->em, $this->tokens, $this->domain);
    }

    public function selectedCompany(): ?int
    {
        $token = $this->tokens->getToken();
        return $token?->hasAttribute(McpChatCompanyChoice::ATTRIBUTE)
            ? $token->getAttribute(McpChatCompanyChoice::ATTRIBUTE) : null;
    }

    public function current(Task $task): ?User
    {
        $token = $this->tokens->getToken();
        $user = $token?->getUser();
        if (!$user instanceof User || !$token->hasAttribute(self::SCOPE)
            || $token->getAttribute(self::SCOPE) !== $task || $task->getClient() !== $user->getPeople()) {
            return null;
        }

        return $this->roles()->getAccessibleCompaniesForPeople($user->getPeople()) !== [] ? $user : null;
    }
}
