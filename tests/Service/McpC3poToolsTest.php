<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

use ControleOnline\Entity\People;
use ControleOnline\Service\McpC3poTools;
use ControleOnline\Service\McpServerService;
use ControleOnline\Service\PeopleRoleService;
use PHPUnit\Framework\TestCase;

/** C3PO monitor as read-only MCP tools of the super admin (api-community#539). */
final class McpC3poToolsTest extends TestCase
{
    protected function setUp(): void
    {
        $_SERVER['C3PO_API_URL'] = 'https://c3po.example.test';
        $_SERVER['C3PO_API_KEY'] = 'k';
    }

    protected function tearDown(): void
    {
        unset($_SERVER['C3PO_API_URL'], $_SERVER['C3PO_API_KEY']);
    }

    public function testListsCompaniesAndServices(): void
    {
        $calls = [];
        $tools = $this->tools(function (string $method, string $path) use (&$calls) {
            $calls[] = [$method, $path];

            return ['status' => 200, 'body' => ['x' => 1]];
        });

        self::assertSame('{"x":1}', $tools->call(McpC3poTools::COMPANIES, [], false));
        $tools->call(McpC3poTools::SERVICES, ['company_id' => 3, 'tab' => 'unmonitored'], false);
        $tools->call(McpC3poTools::SERVICE, ['company_id' => '3', 'service_id' => 'api-1'], false);

        self::assertSame([['GET', '/monitor/companies'], ['GET', '/monitor/companies/3/services?tab=unmonitored'], ['GET', '/monitor/companies/3/services/api-1']], $calls);
    }

    public function testIncidentsOfAllCompanies(): void
    {
        $tools = $this->tools(fn (string $m, string $path) => match ($path) {
            '/monitor/companies' => ['status' => 200, 'body' => ['companies' => [['id' => 1], ['id' => 2]]]],
            '/monitor/companies/1/incidents' => ['status' => 200, 'body' => ['incidents' => [['title' => 'down']]]],
            default => ['status' => 200, 'body' => ['incidents' => []]],
        });

        $result = json_decode($tools->call(McpC3poTools::INCIDENTS, [], false), true);

        self::assertSame([['company_id' => 1, 'title' => 'down']], $result['incidents']);
    }

    public function testRejectsInvalidServiceId(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->tools(fn () => ['status' => 200, 'body' => []])->call(McpC3poTools::SERVICE, ['company_id' => 1, 'service_id' => '../x'], false);
    }

    public function testHttpErrorBecomesException(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->tools(fn () => ['status' => 500, 'body' => null])->call(McpC3poTools::COMPANIES, [], false);
    }

    public function testOnlySuperAdmin(): void
    {
        $other = $this->tools(fn () => ['status' => 200, 'body' => []], false);
        self::assertSame([], $other->definitions(true));
        $this->expectException(\InvalidArgumentException::class);
        $other->call(McpC3poTools::COMPANIES, [], false);
    }

    public function testServedByTheMcpServer(): void
    {
        $server = new McpServerService(false, null, null, null, null, [$this->tools(fn () => ['status' => 200, 'body' => []])]);
        $names = array_column($server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])['result']['tools'], 'name');
        self::assertSame(McpC3poTools::NAMES, array_values(array_intersect($names, McpC3poTools::NAMES)));
        $result = $server->handle(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => McpC3poTools::COMPANIES, 'arguments' => []]])['result'];
        self::assertFalse($result['isError']);
    }

    public function testDisabledWithoutConfiguration(): void
    {
        unset($_SERVER['C3PO_API_KEY']);
        putenv('C3PO_API_KEY');
        self::assertFalse(McpC3poTools::enabled());
        self::assertSame([], $this->tools(fn () => [])->definitions(true));
    }

    private function tools(callable $http, bool $superAdmin = true): McpC3poTools
    {
        $people = $this->createStub(People::class);
        $roles = $this->createStub(PeopleRoleService::class);
        $roles->method('getCurrentPeople')->willReturn($people);
        $roles->method('isSuperAdmin')->willReturn($superAdmin);

        return new McpC3poTools($roles, $http);
    }
}
