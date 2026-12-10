<?php

declare(strict_types=1);

namespace ControleOnline\Service;

/** Tells whether the current MCP user is the platform super admin (owner of the main company). */
interface McpPlatformAdminAwareInterface
{
    public function isUnrestricted(): bool;
}
