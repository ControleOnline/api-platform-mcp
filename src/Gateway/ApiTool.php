<?php

declare(strict_types=1);

namespace ControleOnline\Gateway;

/**
 * The whole API as one MCP tool, "api": search -> describe -> read or write (api-community#1144).
 *
 * MCP clients ask for confirmation per tool, so one tool that also writes cannot be approved "only for reads".
 * With $splitWrites the writes move to a second tool, "api_write", and "api" is announced as read only.
 */
final class ApiTool
{
    public const READ = 'api';
    public const WRITE = 'api_write';
    private const PAGE_SIZE = 12;
    private const LISTING_SIZE = 20;

    /** @param \Closure(string, string, array<string, mixed>, array<string, mixed>|null): array{status: int, body: mixed} $request */
    public function __construct(
        private readonly CatalogReader $reader,
        private readonly \Closure $request,
        private readonly bool $splitWrites = false,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function definitions(bool $mayWrite): array
    {
        $writesHere = $mayWrite && !$this->splitWrites;
        $actions = ['search', 'describe', 'read', ...($writesHere ? ['write'] : [])];
        $writeHelp = match (true) {
            $writesHere => "4. action=write runs an operation with access \"write\". It changes real data: confirm with the user first.\n",
            $mayWrite => "Operations with access \"write\" run in the tool api_write.\n",
            default => "This connection is read only.\n",
        };
        $tools = [[
            'name' => self::READ,
            'description' => "Controle Online business system: orders, customers, companies, invoices, products, stock, deliveries, tasks, marketplaces (Mercado Livre, Shopee).\n"
                . "Also the user's own health data from the On Act app (weight, body composition, steps, sleep, heart rate, goals), when the search finds it.\n"
                . "1. action=search with one or two words for the subject (Portuguese or English, e.g. \"pedidos\", \"fatura\") finds operations. Without query it lists the areas.\n"
                . "2. action=describe with the operation shows its parameters and an example. Skip it when the search result already shows all you need.\n"
                . "3. action=read runs an operation with access \"read\".\n"
                . $writeHelp
                . 'Never guess an operation or an id: what a search does not show is not available to this user, so say so instead of insisting; companies come from "GET /my-companies", other ids from a read. Listings are paginated: pass page in params for more.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'action' => ['type' => 'string', 'enum' => $actions],
                    'query' => ['type' => 'string', 'description' => 'search: subject to look for.'],
                    'area' => ['type' => 'string', 'description' => 'search: only this area, as listed by a search without query.'],
                    'page' => ['type' => 'integer', 'minimum' => 1, 'description' => 'search: page of the results.'],
                    ...self::callProperties(),
                ],
                'required' => ['action'],
                'additionalProperties' => false,
            ],
            'annotations' => ['title' => 'Controle Online', 'readOnlyHint' => !$writesHere, 'destructiveHint' => $writesHere, 'openWorldHint' => true],
        ]];
        if ($mayWrite && $this->splitWrites) {
            $tools[] = [
                'name' => self::WRITE,
                'description' => 'Runs a Controle Online operation with access "write", found and described with the tool api. It changes real data: confirm with the user first.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => self::callProperties(),
                    'required' => ['operation'],
                    'additionalProperties' => false,
                ],
                'annotations' => ['title' => 'Controle Online: changes', 'readOnlyHint' => false, 'destructiveHint' => true, 'openWorldHint' => true],
            ];
        }

        return $tools;
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     * @throws \InvalidArgumentException with what to do next, for the AI to read
     */
    public function call(string $name, array $arguments, bool $mayWrite): array
    {
        $action = match ($name) {
            self::READ => $arguments['action'] ?? null,
            self::WRITE => 'write',
            default => throw new \InvalidArgumentException("Unknown tool: {$name}"),
        };

        if ($action === 'write') {
            if (!$mayWrite) {
                throw new \InvalidArgumentException('This connection was authorized for reading only. To change data, the user must reconnect the Controle Online connector and approve write access (mcp:write).');
            }
            if ($name === self::READ && $this->splitWrites) {
                throw new \InvalidArgumentException('Use the tool api_write to change data.');
            }
        }

        return match ($action) {
            'search' => $this->search($arguments),
            'describe' => OperationView::full($this->operation($arguments)),
            'read', 'write' => $this->run($action, $arguments),
            default => throw new \InvalidArgumentException('action must be search, describe, read or write.'),
        };
    }

    /** @return array<string, array<string, mixed>> */
    private static function callProperties(): array
    {
        return [
            'operation' => ['type' => 'string', 'description' => 'Operation exactly as found by search, e.g. "GET /orders/{id}".'],
            'params' => ['type' => 'object', 'description' => 'Path and query parameters by name, e.g. {"id": 10}.'],
            'body' => ['type' => 'object', 'description' => 'Fields sent by a write operation.'],
        ];
    }

    /** @param array<string, mixed> $arguments */
    private function search(array $arguments): array
    {
        ['areas' => $areas, 'operations' => $operations] = $this->reader->catalog();
        $query = trim((string) ($arguments['query'] ?? ''));
        $area = trim((string) ($arguments['area'] ?? ''));
        if ($query === '' && $area === '') {
            $counts = array_count_values(array_column($operations, 'area'));

            return ['areas' => array_values(array_map(
                static fn (string $id, int $count): array => ['area' => $id, 'about' => $areas[$id] ?? $id, 'operations' => $count],
                array_keys($counts),
                $counts
            ))];
        }

        if ($area !== '') {
            $operations = array_values(array_filter($operations, static fn (array $operation): bool => $operation['area'] === $area));
            if ($operations === []) {
                throw new \InvalidArgumentException("There is nothing for you in the area \"{$area}\". Search without query and area to list the areas.");
            }
        }
        $found = OperationSearch::find($operations, $query);
        $page = max(1, (int) ($arguments['page'] ?? 1));
        $shown = array_slice($found, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE);
        $result = ['total' => count($found), 'page' => $page, 'operations' => array_map(OperationView::line(...), $shown)];
        if ($found === []) {
            $result['hint'] = 'Try another word (a synonym, or English), or search without query to list the areas. What the user has no permission for is not listed.';
        } elseif (count($found) > $page * self::PAGE_SIZE) {
            $result['next_page'] = $page + 1;
        }

        return $result;
    }

    /** @param array<string, mixed> $arguments */
    private function run(string $action, array $arguments): array
    {
        $operation = $this->operation($arguments);
        $access = OperationView::access($operation);
        if ($access !== $action) {
            throw new \InvalidArgumentException($access === 'write'
                ? 'This operation changes data: it needs ' . ($this->splitWrites ? 'the tool api_write.' : 'action=write.')
                : 'This operation only reads: use action=read' . ($this->splitWrites ? ' of the tool api.' : '.'));
        }

        [$path, $query] = $this->address($operation, (array) ($arguments['params'] ?? []));
        if ($operation['kind'] === 'rest' && $operation['collection']) {
            $query += ['itemsPerPage' => self::LISTING_SIZE];
        }
        $body = in_array($operation['method'], ['POST', 'PUT', 'PATCH'], true) ? (array) ($arguments['body'] ?? []) : null;

        $response = ($this->request)($operation['method'], $path, $query, $body);
        if ($response['status'] === 401) {
            // Either the token ended or the endpoint says 401 about its own integration; the catalog tells which.
            $this->reader->catalog(true);
        }
        if ($response['status'] >= 300) {
            throw new \InvalidArgumentException(ApiError::explain($response['status'], $response['body']));
        }

        return ['status' => $response['status'], 'data' => $response['body']];
    }

    /**
     * @param array<string, mixed> $operation
     * @param array<string, mixed> $params
     * @return array{string, array<string, mixed>}
     */
    private function address(array $operation, array $params): array
    {
        $accepted = OperationView::params($operation);
        $path = $operation['path'];
        $query = [];
        foreach ($params as $name => $value) {
            $name = isset($accepted[$name . '[]']) ? $name . '[]' : (string) $name;
            if (!isset($accepted[$name])) {
                throw new \InvalidArgumentException("Unknown parameter {$name}. Accepted: " . (implode(', ', array_keys($accepted)) ?: 'none') . '.');
            }
            if (str_contains($path, '{' . $name . '}')) {
                $text = is_scalar($value) ? (string) $value : '';
                if (in_array($text, ['', '.', '..'], true)) {
                    throw new \InvalidArgumentException("Parameter {$name} is not a valid identifier.");
                }
                $path = str_replace('{' . $name . '}', rawurlencode($text), $path);
            } elseif ($value !== null) {
                // "id[]" => [1, 2] goes as id[0]=1&id[1]=2.
                $query[str_ends_with($name, '[]') ? substr($name, 0, -2) : $name] = str_ends_with($name, '[]') ? (array) $value : $value;
            }
        }
        $missing = array_filter(
            array_keys(array_filter($accepted, static fn (array $schema): bool => $schema['required'])),
            static fn (string $name): bool => ($params[$name] ?? null) === null || $params[$name] === ''
        );
        if ($missing !== []) {
            throw new \InvalidArgumentException('Missing in params: ' . implode(', ', $missing) . '.');
        }

        return [$path, $query];
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function operation(array $arguments): array
    {
        $key = trim((string) ($arguments['operation'] ?? ''));
        $operations = $this->reader->catalog()['operations'];
        foreach ($operations as $operation) {
            if (OperationView::key($operation) === $key) {
                return $operation;
            }
        }

        $similar = array_map(OperationView::key(...), array_slice(OperationSearch::find($operations, $key), 0, 3));
        throw new \InvalidArgumentException(
            ($key === '' ? 'operation is required.' : "The operation \"{$key}\" does not exist or is not available to this user.")
            . ($key !== '' && $similar !== [] ? ' Similar: ' . implode('; ', $similar) . '.' : '')
            . ' Use action=search to find it.'
        );
    }
}
