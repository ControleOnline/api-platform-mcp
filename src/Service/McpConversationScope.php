<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use ControleOnline\Entity\People;
use ControleOnline\Entity\Task;

/**
 * The conversation the attendance AI is answering right now, in this process (api-platform-mcp#195).
 *
 * Opened by the AI's own MCP client (McpChatToolbox) around each tools/list and tools/call: only then the MCP
 * lists and runs the conversation tools (McpConversationTools). An external MCP client never opens it, so it never
 * sees nor calls them.
 */
class McpConversationScope
{
    /** @var list<array{channel: string, task: Task, company: People}> */
    private array $stack = [];

    /**
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public function within(string $channel, Task $task, People $company, callable $fn): mixed
    {
        $this->stack[] = ['channel' => $channel, 'task' => $task, 'company' => $company];
        try {
            return $fn();
        } finally {
            array_pop($this->stack);
        }
    }

    /** @return array{channel: string, task: Task, company: People}|null */
    public function current(): ?array
    {
        return $this->stack === [] ? null : $this->stack[array_key_last($this->stack)];
    }
}
