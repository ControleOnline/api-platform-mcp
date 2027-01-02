<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Catalog of the API endpoints read from the API Platform metadata (api-community#549).
 *
 * - REST: every HTTP operation API Platform describes is listed automatically, so a new resource or operation
 *   becomes an MCP tool without any change here.
 * - Custom controllers: listed only when present in $customTools ("METHOD /path" => name, resource, description,
 *   query, required, body, write), because only a person knows what such an endpoint does, expects and returns.
 *   A custom entry stands on its own: plain Symfony routes that API Platform never describes (e.g. the Mercado
 *   Livre shipping-label controller) are listed from the allowlist alone, without any API Platform metadata.
 * - Never listed: operations not exposed or hidden from the docs (openapi: false), operations marked
 *   extraProperties: {mcp: false}, internal paths ($excludedPaths), excluded resources ($excludedResources)
 *   and operations whose resource security denies the current user.
 *
 * The API Platform services are optional (typed as object): without them the catalog is empty, so the package
 * still works in an app without API Platform.
 */
class ApiPlatformMcpApiCatalog implements McpApiCatalogInterface
{
    /** Controllers API Platform uses for its own (REST) operations. */
    private const REST_CONTROLLERS = ['api_platform.action.placeholder', 'api_platform.symfony.main_controller'];
    private const NOT_EXPOSED_CONTROLLER = 'api_platform.action.not_exposed';
    private const FILTER_TYPES = ['int' => 'integer', 'integer' => 'integer', 'float' => 'number', 'bool' => 'boolean',
        'boolean' => 'boolean', 'array' => 'array', 'string' => 'string'];

    /**
     * @param array<string, array<string, mixed>> $customTools allowlist of custom endpoints, keyed by "METHOD /path"
     * @param list<string> $excludedPaths path prefixes never exposed
     * @param list<string> $excludedResources resource short names never exposed
     */
    public function __construct(
        private readonly ?object $resourceNameCollectionFactory = null,
        private readonly ?object $resourceMetadataCollectionFactory = null,
        private readonly ?object $filterLocator = null, // PSR-11 locator of the API Platform filters
        private readonly ?object $resourceAccessChecker = null,
        private readonly ?RequestStack $requestStack = null,
        private readonly array $customTools = [],
        private readonly array $excludedPaths = [],
        private readonly array $excludedResources = [],
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function operations(): array
    {
        $operations = [];
        if ($this->resourceNameCollectionFactory !== null && $this->resourceMetadataCollectionFactory !== null) {
            $operations = $this->resourceOperations();
        }

        // Standalone custom endpoints (plain Symfony routes): the allowlist is the whole declaration, so they are
        // listed even when API Platform describes no such operation. When API Platform does describe the same
        // method+path, that entry (with its resource security pre-check) wins and the allowlist only configures it.
        $seen = [];
        foreach ($operations as $operation) {
            $seen[$operation['method'] . ' ' . $operation['path']] = true;
        }
        foreach ($this->customTools as $key => $config) {
            $entry = $this->customEntry((string) $key, $config);
            if ($entry !== null && !isset($seen[$entry['method'] . ' ' . $entry['path']])) {
                $operations[] = $entry;
            }
        }

        return $operations;
    }

    /** @return list<array<string, mixed>> operations API Platform describes (REST automatic, custom allowlisted) */
    private function resourceOperations(): array
    {
        $operations = [];
        foreach ($this->resourceNameCollectionFactory->create() as $resourceClass) {
            try {
                $resources = $this->resourceMetadataCollectionFactory->create($resourceClass);
            } catch (\Throwable $e) {
                // One broken resource must not hide the others.
                $this->logger?->warning('MCP API catalog skipped a resource', ['class' => $resourceClass, 'exception_class' => $e::class]);
                continue;
            }
            foreach ($resources as $resource) {
                foreach ($resource->getOperations() ?? [] as $operation) {
                    $entry = $this->entry((string) $resourceClass, $operation);
                    if ($entry !== null) {
                        $operations[] = $entry;
                    }
                }
            }
        }

        return $operations;
    }

    /** @return array<string, mixed>|null */
    private function entry(string $resourceClass, object $operation): ?array
    {
        if (!method_exists($operation, 'getMethod') || !method_exists($operation, 'getUriTemplate')) {
            return null; // GraphQL and other non-HTTP operations
        }
        $method = strtoupper((string) $operation->getMethod());
        $path = self::path((string) ($operation->getRoutePrefix() ?? '') . (string) ($operation->getUriTemplate() ?? ''));
        $resource = (string) ($operation->getShortName() ?? self::shortName($resourceClass));
        $extra = $operation->getExtraProperties() ?? [];

        if ($path === '' || $method === '' || ($extra['mcp'] ?? null) === false || $operation->getOpenapi() === false
            || $this->excludedPath($path) || in_array($resource, $this->excludedResources, true)) {
            return null;
        }

        $controller = $operation->getController();
        if ($controller === self::NOT_EXPOSED_CONTROLLER || str_ends_with($operation::class, '\\NotExposed')) {
            return null;
        }
        $custom = is_string($controller) && $controller !== '' && !in_array($controller, self::REST_CONTROLLERS, true);
        $config = $this->customTools[$method . ' ' . $path] ?? null;
        if ($custom && !is_array($config)) {
            return null; // custom controllers only when allowlisted
        }

        if (!$this->granted($resourceClass, $operation->getSecurity())) {
            return null;
        }

        $collection = str_ends_with($operation::class, '\\GetCollection')
            || (interface_exists('ApiPlatform\\Metadata\\CollectionOperationInterface')
                && is_a($operation, 'ApiPlatform\\Metadata\\CollectionOperationInterface'));

        $entry = [
            'resource' => $resource,
            'method' => $method,
            'path' => $path,
            'collection' => $collection,
            'kind' => $custom ? 'custom' : 'rest',
            'description' => (string) ($operation->getDescription() ?? ''),
            'query' => $method === 'GET' && $collection && !$custom
                ? $this->filters($resourceClass, (array) ($operation->getFilters() ?? []))
                : [],
            'body' => in_array($method, ['POST', 'PUT', 'PATCH'], true) && !$custom
                ? ['type' => 'object', 'description' => "Fields of {$resource} as accepted by the API (JSON). Relations are IRIs, e.g. \"/people/1\"."]
                : null,
        ];

        if (is_array($config)) {
            $entry['description'] = (string) ($config['description'] ?? $entry['description']);
            $entry['query'] = is_array($config['query'] ?? null) ? $config['query'] : [];
            $entry['body'] = is_array($config['body'] ?? null) ? $config['body'] : null;
            $entry['required'] = self::stringList($config['required'] ?? null);
            $entry['write'] = ($config['write'] ?? false) === true;
            if (is_string($config['name'] ?? null) && $config['name'] !== '') {
                $entry['name'] = $config['name'];
            }
        }

        return $entry;
    }

    /**
     * One allowlisted custom endpoint declared only in $customTools ("METHOD /path"), with no API Platform
     * operation behind it. Invalid declarations and excluded paths/resources are skipped, never listed.
     *
     * @return array<string, mixed>|null
     */
    private function customEntry(string $key, mixed $config): ?array
    {
        if (!is_array($config) || preg_match('#^(GET|HEAD|POST|PUT|PATCH|DELETE) (/\S*)$#', trim($key), $matches) !== 1) {
            return null;
        }
        [, $method, $path] = $matches;
        $path = self::path($path);
        $resource = is_string($config['resource'] ?? null) && $config['resource'] !== '' ? $config['resource'] : 'Custom';
        if ($path === '' || $this->excludedPath($path) || in_array($resource, $this->excludedResources, true)) {
            return null;
        }

        $entry = [
            'resource' => $resource,
            'method' => $method,
            'path' => $path,
            'collection' => ($config['collection'] ?? false) === true,
            'kind' => 'custom',
            'description' => (string) ($config['description'] ?? ''),
            'query' => is_array($config['query'] ?? null) ? $config['query'] : [],
            'body' => is_array($config['body'] ?? null) ? $config['body'] : null,
            'required' => self::stringList($config['required'] ?? null),
            'write' => ($config['write'] ?? false) === true,
        ];
        if (is_string($config['name'] ?? null) && $config['name'] !== '') {
            $entry['name'] = $config['name'];
        }

        return $entry;
    }

    /** @return list<string> */
    private static function stringList(mixed $value): array
    {
        return is_array($value)
            ? array_values(array_filter($value, static fn (mixed $item): bool => is_string($item) && $item !== ''))
            : [];
    }

    /**
     * Query parameters of the collection filters, as API Platform describes them.
     *
     * @param list<string> $filterIds
     * @return array<string, array<string, mixed>>
     */
    private function filters(string $resourceClass, array $filterIds): array
    {
        $query = [];
        foreach ($filterIds as $filterId) {
            if ($this->filterLocator === null || !is_string($filterId) || !$this->filterLocator->has($filterId)) {
                continue;
            }
            try {
                $description = $this->filterLocator->get($filterId)->getDescription($resourceClass);
            } catch (\Throwable) {
                continue;
            }
            foreach ((array) $description as $parameter => $definition) {
                if (!is_string($parameter) || !is_array($definition)) {
                    continue;
                }
                $type = self::FILTER_TYPES[strtolower((string) ($definition['type'] ?? 'string'))] ?? 'string';
                $schema = ['type' => $type];
                if ($type === 'array' || str_ends_with($parameter, '[]')) {
                    $schema = ['type' => 'array', 'items' => ['type' => 'string']];
                }
                if (is_string($definition['description'] ?? null) && $definition['description'] !== '') {
                    $schema['description'] = $definition['description'];
                }
                $query[$parameter] = $schema;
            }
        }

        return $query;
    }

    /** Resource security of the operation, evaluated without an object; expressions that need one are left to the API. */
    private function granted(string $resourceClass, ?string $expression): bool
    {
        if ($expression === null || $expression === '' || $this->resourceAccessChecker === null) {
            return true;
        }
        try {
            return (bool) $this->resourceAccessChecker->isGranted($resourceClass, $expression, [
                'object' => null,
                'previous_object' => null,
                'request' => $this->requestStack?->getCurrentRequest(),
            ]);
        } catch (\Throwable $e) {
            // Listed anyway (expression needs an object, etc.): the API checks it again on the call.
            $this->logger?->info('MCP API catalog could not pre-check an operation security', ['class' => $resourceClass, 'exception_class' => $e::class]);

            return true;
        }
    }

    private function excludedPath(string $path): bool
    {
        foreach ($this->excludedPaths as $prefix) {
            if (is_string($prefix) && $prefix !== '' && str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /** "/people/{id}{._format}" -> "/people/{id}" */
    public static function path(string $uriTemplate): string
    {
        $path = str_replace('{._format}', '', $uriTemplate);

        return $path === '' ? '' : '/' . ltrim($path, '/');
    }

    private static function shortName(string $class): string
    {
        $position = strrpos($class, '\\');

        return $position === false ? $class : substr($class, $position + 1);
    }
}
