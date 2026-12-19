<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service\Fixtures;

/** Minimal stand-in for an API Platform HttpOperation (the package does not depend on api-platform/core). */
class Operation
{
    /**
     * @param list<string> $filters
     * @param array<string, mixed> $extra
     */
    public function __construct(
        private readonly string $method,
        private readonly string $uriTemplate,
        private readonly string $shortName,
        private readonly ?string $controller = null,
        private readonly array $filters = [],
        private readonly ?string $security = null,
        private readonly ?string $description = null,
        private readonly ?bool $openapi = null,
        private readonly array $extra = [],
    ) {
    }

    public function getMethod(): string { return $this->method; }
    public function getUriTemplate(): string { return $this->uriTemplate; }
    public function getRoutePrefix(): ?string { return null; }
    public function getShortName(): string { return $this->shortName; }
    public function getController(): ?string { return $this->controller; }
    /** @return list<string> */
    public function getFilters(): array { return $this->filters; }
    public function getSecurity(): ?string { return $this->security; }
    public function getDescription(): ?string { return $this->description; }
    public function getOpenapi(): ?bool { return $this->openapi; }
    /** @return array<string, mixed> */
    public function getExtraProperties(): array { return $this->extra; }
}
