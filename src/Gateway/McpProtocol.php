<?php

declare(strict_types=1);

namespace ControleOnline\Gateway;

use Psr\Log\LoggerInterface;

/** JSON-RPC side of the MCP: handshake, tools/list and tools/call. */
final class McpProtocol
{
    private const VERSION = '2024-11-05';

    public function __construct(
        private readonly ApiTool $tool,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function describe(): array
    {
        return [
            'protocolVersion' => self::VERSION,
            'capabilities' => ['tools' => new \stdClass()],
            'serverInfo' => ['name' => 'controleonline-mcp', 'version' => '2.0.0'],
            'instructions' => 'Controle Online: use the tool api to search an operation, describe it if needed, and run it.',
        ];
    }

    /**
     * @param array<string, mixed> $message
     * @return array<string, mixed>|null null for notifications, which have no answer
     */
    public function handle(array $message, bool $mayWrite): ?array
    {
        $method = $message['method'] ?? null;
        if (!is_string($method) || $method === '') {
            return self::error($message['id'] ?? null, -32600, 'Invalid Request');
        }
        if (!array_key_exists('id', $message)) {
            return null;
        }

        try {
            $result = match ($method) {
                'initialize' => $this->describe(),
                'ping' => new \stdClass(),
                'tools/list' => ['tools' => $this->tool->definitions($mayWrite)],
                'tools/call' => $this->call(is_array($message['params'] ?? null) ? $message['params'] : [], $mayWrite),
                default => null,
            };
        } catch (\Throwable $exception) {
            $this->logger?->error('MCP request failed', ['method' => $method, 'exception' => $exception]);

            return self::error($message['id'], -32603, 'The Controle Online API is not available now');
        }

        return $result === null
            ? self::error($message['id'], -32601, "Method not found: {$method}")
            : ['jsonrpc' => '2.0', 'id' => $message['id'], 'result' => $result];
    }

    /** @param array<string, mixed> $params */
    private function call(array $params, bool $mayWrite): array
    {
        try {
            $text = json_encode(
                $this->tool->call((string) ($params['name'] ?? ''), (array) ($params['arguments'] ?? []), $mayWrite),
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
            );
        } catch (\InvalidArgumentException $exception) {
            return ['content' => [['type' => 'text', 'text' => $exception->getMessage()]], 'isError' => true];
        }

        return ['content' => [['type' => 'text', 'text' => $text]], 'isError' => false];
    }

    /** @return array<string, mixed> */
    private static function error(mixed $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
