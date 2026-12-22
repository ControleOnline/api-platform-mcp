<?php

declare(strict_types=1);

namespace ControleOnline\Service;

/** MediaWiki refused an authenticated call (assert=user): the gateway logs in again and retries once. */
final class McpWikiSessionExpired extends \RuntimeException
{
}
