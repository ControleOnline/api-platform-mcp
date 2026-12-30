<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

use ControleOnline\Entity\Integration;
use ControleOnline\Entity\People;
use ControleOnline\Entity\Task;
use ControleOnline\Service\McpChatLlmClient;
use ControleOnline\Service\McpChatPrompts;
use ControleOnline\Service\McpChatProviderConfig;
use ControleOnline\Service\McpChatProviderUnavailableException;
use ControleOnline\Service\McpChatQueue;
use ControleOnline\Service\McpChatRetryLaterException;
use ControleOnline\Service\McpChatService;
use ControleOnline\Service\McpChatTickets;
use ControleOnline\Service\McpChatToolbox;
use ControleOnline\Service\McpCompanyScopeProviderInterface;
use ControleOnline\Service\McpServerService;
use ControleOnline\Service\StatusService;
use ControleOnline\Service\TicketRulesService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;

/** "Acionar IA" takes the responsible person off the request and "Assumir" makes who clicked the responsible. */
final class McpChatResponsibleTest extends TestCase
{
    private const COMPANY = 1;
    private const ATTENDANT = 26;
    private const PICKED = 20;

    /** @return iterable<string, array{string, ?int}> */
    public static function assigned(): iterable
    {
        yield 'support: the AI is the responsible' => ['support', null];
        yield 'opportunity: keeps its salesman' => ['relationship', self::ATTENDANT];
    }

    #[DataProvider('assigned')]
    public function testCallingTheAi(string $type, ?int $responsible): void
    {
        $task = $this->task($type, $this->people(self::ATTENDANT));
        $this->service($task, $this->people(self::ATTENDANT))->assign(113, null, null, self::COMPANY);

        self::assertSame('auto', $task->getAiAgent());
        self::assertSame($responsible, $task->getTaskFor()?->getId());
    }

    /** @return iterable<string, array{string, ?int, bool, int}> type, responsible before, may answer, responsible after */
    public static function takenOver(): iterable
    {
        yield 'who takes it over is the responsible' => ['support', null, true, 27];
        yield 'even when someone else still was' => ['support', self::ATTENDANT, true, 27];
        yield 'who does not answer support: the rule picks' => ['support', null, false, self::PICKED];
        yield 'opportunity with a salesman keeps them' => ['relationship', self::ATTENDANT, true, self::ATTENDANT];
        yield 'opportunity without one' => ['relationship', null, true, 27];
    }

    #[DataProvider('takenOver')]
    public function testTakingOver(string $type, ?int $before, bool $mayAnswer, int $after): void
    {
        $task = $this->task($type, $before ? $this->people($before) : null);
        $task->setAiAgent('auto');
        $this->service($task, $this->people(27), $mayAnswer)->humanHandoff(113, $type, self::COMPANY);

        self::assertNull($task->getAiAgent());
        self::assertSame($after, $task->getTaskFor()?->getId());
    }

    public function testAiHandingOverStillUsesTheRule(): void
    {
        $task = $this->task('support', null);
        $task->setAiAgent('auto');
        $this->toolbox(true)->handoff($task, $task->getProvider(), ['type' => 'support', 'summary' => 'x']);

        self::assertSame(self::PICKED, $task->getTaskFor()?->getId());
    }

    /** @return iterable<string, array{string, ?int, int, ?string, ?int}> type, responsible before, retry, AI after, responsible after */
    public static function failures(): iterable
    {
        $last = McpChatService::PROVIDER_RETRIES;
        yield 'opportunity goes back to its salesman' => ['relationship', self::ATTENDANT, $last, null, self::ATTENDANT];
        yield 'opportunity without one: the rule finds the salesman of the client' => ['relationship', null, $last, null, self::PICKED];
        yield 'support: the rule picks' => ['support', null, $last, null, self::PICKED];
        yield 'still retrying: the AI keeps it' => ['support', null, 0, 'auto', null];
        yield 'contact in triage has no team yet' => ['ia', null, $last, 'auto', null];
    }

    #[DataProvider('failures')]
    public function testAiThatCannotAnswerGivesTheRequestToAPerson(string $type, ?int $before, int $retry, ?string $ai, ?int $after): void
    {
        $task = $this->task($type, $before ? $this->people($before) : null);
        $task->setAiAgent('auto');
        $integration = $this->createStub(Integration::class);
        $integration->method('getBody')->willReturn((string) json_encode(['task_id' => 113, 'interaction_id' => 0, 'company_id' => self::COMPANY]));
        $integration->method('getRetry')->willReturn($retry);
        try {
            $this->service($task, $this->people(27))->integrate($integration);
        } catch (McpChatRetryLaterException) {
        }

        self::assertSame($ai, $task->getAiAgent());
        self::assertSame($after, $task->getTaskFor()?->getId());
    }

    private function service(Task $task, People $me, bool $mayAnswer = true): McpChatService
    {
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(function (string $class) use ($task) {
            $repository = $this->createStub(EntityRepository::class);
            $repository->method('find')->willReturn(match ($class) {
                Task::class => $task,
                People::class => $task->getProvider(),
                default => null,
            });
            $repository->method('findBy')->willReturn([]);

            return $repository;
        });
        $security = $this->createStub(Security::class);
        $user = $this->createStub(\ControleOnline\Entity\User::class);
        $user->method('getPeople')->willReturn($me);
        $security->method('getUser')->willReturn($user);
        $providers = $this->createStub(McpChatProviderConfig::class);
        $providers->method('resolve')->willReturn(['gemini', []]);
        $providers->method('candidates')->willReturn([['gemini', []]]);
        $llm = $this->createStub(McpChatLlmClient::class);
        $llm->method('run')->willThrowException(new McpChatProviderUnavailableException('HTTP 503'));
        $scope = $this->createStub(McpCompanyScopeProviderInterface::class);
        $scope->method('listForCurrentUser')->willReturn([['id' => self::COMPANY]]);

        return new McpChatService(
            $em,
            $security,
            $providers,
            $llm,
            $this->toolbox($mayAnswer),
            new McpChatPrompts(),
            $this->createStub(McpChatTickets::class),
            $this->createStub(McpChatQueue::class),
            $scope,
        );
    }

    private function toolbox(bool $mayAnswer): McpChatToolbox
    {
        $rules = $this->createStub(TicketRulesService::class);
        $rules->method('isResponder')->willReturn($mayAnswer);
        $rules->method('pickResponsible')->willReturn($this->people(self::PICKED));

        return new McpChatToolbox(
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(McpServerService::class),
            $this->createStub(StatusService::class),
            null,
            $rules,
        );
    }

    private function task(string $type, ?People $responsible): Task
    {
        $task = new Task();
        $task->setType($type);
        $task->setProvider($this->people(self::COMPANY));
        $task->setTaskFor($responsible);
        $task->setAnnounce(['5511999998888']);

        return $task;
    }

    private function people(int $id): People
    {
        $people = $this->createStub(People::class);
        $people->method('getId')->willReturn($id);
        $people->method('getName')->willReturn('Pessoa ' . $id);

        return $people;
    }
}
