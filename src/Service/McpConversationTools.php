<?php

declare(strict_types=1);

namespace ControleOnline\Service;

/**
 * MCP tools of the conversation the attendance AI is answering (api-platform-mcp#195, rule of app-community#1878:
 * the AI accesses ONLY the MCP): classify_task, handoff_to_human, resolve_ticket, register_contact, find_requests,
 * open_separate_request, knowledge_search and knowledge_get (MediaWiki / WordPress of the company).
 *
 * They exist only while the AI's MCP client has the conversation open (McpConversationScope) and only for it:
 * conversation_id is filled by that client and must be the open conversation.
 */
class McpConversationTools implements McpToolProviderInterface
{
    /** Read-only: still offered when the MCP server runs read-only. */
    private const READS = [...McpKnowledgeBase::NAMES, McpChatRequestTools::FIND];

    public function __construct(
        private readonly McpConversationScope $scope,
        private readonly McpChatToolbox $toolbox,
    ) {
    }

    public function definitions(bool $writeEnabled): array
    {
        $open = $this->scope->current();
        if ($open === null) {
            return [];
        }
        $tools = [];
        foreach ($this->toolbox->conversationDefinitions($open['channel'], $open['task']) as $tool) {
            if (!$writeEnabled && !in_array($tool['name'], self::READS, true)) {
                continue;
            }
            $schema = $tool['schema'];
            if (!is_array($schema['properties'] ?? null)) {
                $schema['properties'] = [];
            }
            $schema['properties'][McpChatAdminTools::CONVERSATION_ARG] = ['type' => 'integer', 'minimum' => 1,
                'description' => 'Conversation (request id) being answered; filled by the AI client.'];
            $tools[] = ['name' => $tool['name'], 'description' => $tool['description'], 'inputSchema' => $schema];
        }

        return $tools;
    }

    public function call(string $name, array $arguments, bool $writeEnabled): mixed
    {
        $open = $this->scope->current();
        if ($open === null) {
            throw new \InvalidArgumentException('Only the AI answering a conversation may use this tool.');
        }
        $id = (int) ($arguments[McpChatAdminTools::CONVERSATION_ARG] ?? 0);
        unset($arguments[McpChatAdminTools::CONVERSATION_ARG]);
        $expected = (int) $open['task']->getId();
        if ($expected > 0 && $id !== $expected) {
            throw new \InvalidArgumentException('conversation_id is not the conversation being answered.');
        }
        if (!$writeEnabled && !in_array($name, self::READS, true)) {
            throw new \InvalidArgumentException('Write operations are disabled.');
        }

        return $this->toolbox->runConversationTool($open['channel'], $name, $arguments, $open['task'], $open['company']);
    }
}
