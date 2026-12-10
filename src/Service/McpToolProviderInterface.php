<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Tools that another package or app adds to the /mcp server (same endpoint, OAuth and discovery).
 *
 * Implementations are tagged automatically (autoconfigure) and listed after the built-in tools. Each provider
 * returns only the tools the current user may call; names must be unique (use a prefix, e.g. monitor_).
 * $writeEnabled is false when the server runs read-only ($readOnly of McpServerService): hide or refuse
 * mutation tools then. The provider checks its own permissions (business write providers are not required).
 */
#[AutoconfigureTag('controleonline.mcp_tool_provider')]
interface McpToolProviderInterface
{
    /** @return list<array{name: string, description: string, inputSchema: array<string, mixed>}> */
    public function definitions(bool $writeEnabled): array;

    /**
     * Result of the tool, serialized as the text content of the response.
     *
     * @param array<string, mixed> $arguments
     * @throws \InvalidArgumentException with a message for the caller when the call is invalid or not allowed
     */
    public function call(string $name, array $arguments, bool $writeEnabled): mixed;
}
