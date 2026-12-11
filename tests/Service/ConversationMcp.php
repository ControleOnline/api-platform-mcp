<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

use ControleOnline\Service\McpChatToolbox;
use ControleOnline\Service\McpConversationScope;
use ControleOnline\Service\McpConversationTools;
use ControleOnline\Service\McpServerService;

/**
 * Test MCP server for the attendance AI (api-platform-mcp#195): the conversation tools are served by the real
 * McpConversationTools provider; every other call goes to $inner (a stub of the other tools), as in the app.
 */
final class ConversationMcp
{
    /** @param callable(McpServerService, McpConversationScope): McpChatToolbox $make */
    public static function toolbox(?McpServerService $inner, callable $make): McpChatToolbox
    {
        $providers = new \ArrayObject();
        $real = new McpServerService(false, null, null, null, $providers);
        $server = new class ($inner, $real) extends McpServerService {
            public function __construct(private readonly ?McpServerService $inner, private readonly McpServerService $real)
            {
                parent::__construct(false);
            }

            public function handle(array $payload): array
            {
                $method = $payload['method'] ?? '';
                if ($method === 'tools/list') {
                    $own = (array) ($this->real->handle($payload)['result']['tools'] ?? []);
                    $own = array_values(array_filter($own, static fn (array $t): bool => !in_array($t['name'], ['health_check', 'list_capabilities', 'list_my_companies'], true)));
                    $other = (array) ($this->inner?->handle($payload)['result']['tools'] ?? []);

                    return ['result' => ['tools' => [...$own, ...$other]]];
                }
                if ($method === 'tools/call') {
                    $listed = array_column((array) ($this->real->handle(['method' => 'tools/list', 'id' => 0, 'jsonrpc' => '2.0'])['result']['tools'] ?? []), 'name');
                    if (in_array($payload['params']['name'] ?? '', $listed, true) || $this->inner === null) {
                        return $this->real->handle($payload);
                    }
                }

                return $this->inner?->handle($payload) ?? [];
            }
        };
        $scope = new McpConversationScope();
        $toolbox = $make($server, $scope);
        $providers->append(new McpConversationTools($scope, $toolbox));

        return $toolbox;
    }
}
