<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

use ControleOnline\Service\McpServerService;
use ControleOnline\Service\McpToolProviderInterface;
use PHPUnit\Framework\TestCase;

final class McpToolProviderTest extends TestCase
{
    private function provider(): McpToolProviderInterface
    {
        return new class implements McpToolProviderInterface {
            public function definitions(bool $writeEnabled): array
            {
                $tools = [['name' => 'demo_read', 'description' => 'Read', 'inputSchema' => ['type' => 'object']]];
                if ($writeEnabled) {
                    $tools[] = ['name' => 'demo_write', 'description' => 'Write', 'inputSchema' => ['type' => 'object']];
                }

                return $tools;
            }

            public function call(string $name, array $arguments, bool $writeEnabled): mixed
            {
                if (($arguments['fail'] ?? false) === true) {
                    throw new \InvalidArgumentException('Não permitido.');
                }

                return ['tool' => $name, 'write' => $writeEnabled];
            }
        };
    }

    public function testProviderToolsAreListedAndCalled(): void
    {
        $server = new McpServerService(false, null, null, null, [$this->provider()]);
        $names = array_column($server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])['result']['tools'], 'name');
        $this->assertContains('demo_read', $names);
        $this->assertContains('demo_write', $names);

        $result = $server->handle(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'demo_write', 'arguments' => []]])['result'];
        $this->assertFalse($result['isError']);
        $this->assertSame(['tool' => 'demo_write', 'write' => true], json_decode($result['content'][0]['text'], true));
    }

    public function testReadOnlyServerHidesWriteToolsAndProviderErrorsAreToolErrors(): void
    {
        $server = new McpServerService(true, null, null, null, [$this->provider()]);
        $names = array_column($server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])['result']['tools'], 'name');
        $this->assertNotContains('demo_write', $names);

        $unknown = $server->handle(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'demo_write']]);
        $this->assertArrayHasKey('error', $unknown);

        $denied = $server->handle(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'demo_read', 'arguments' => ['fail' => true]]])['result'];
        $this->assertTrue($denied['isError']);
        $this->assertSame('Não permitido.', $denied['content'][0]['text']);
    }

    public function testWithoutBusinessToolsOnlyBaseAndProviderToolsAreListed(): void
    {
        $server = new McpServerService(true, null, null, null, [$this->provider()]);
        $names = array_column($server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])['result']['tools'], 'name');
        $this->assertSame(['list_my_companies', 'health_check', 'demo_read', 'list_capabilities'], $names);
    }

    /** api-platform-mcp#194: text returned by a provider (Paperclip) is not JSON-encoded a second time. */
    public function testTextResultIsNotEncodedTwice(): void
    {
        $text = new class implements McpToolProviderInterface {
            public function definitions(bool $writeEnabled): array
            {
                return [['name' => 'demo_text', 'description' => 'Text', 'inputSchema' => ['type' => 'object']]];
            }

            public function call(string $name, array $arguments, bool $writeEnabled): mixed
            {
                return '{"issues":[{"id":"CON-1"}]}';
            }
        };
        $server = new McpServerService(true, null, null, null, [$text]);
        $result = $server->handle(['jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/call', 'params' => ['name' => 'demo_text', 'arguments' => []]])['result'];

        $this->assertSame('{"issues":[{"id":"CON-1"}]}', $result['content'][0]['text']);
        $this->assertSame([['id' => 'CON-1']], json_decode($result['content'][0]['text'], true)['issues']);
    }
}
