<?php

declare(strict_types=1);

namespace ControleOnline\Gateway;

/** How a catalog operation is shown to the AI: one line in a search, everything in a description. */
final class OperationView
{
    private const MAX_PARAMS_IN_LINE = 14;
    private const PAGINATION = [
        'page' => ['type' => 'integer', 'description' => 'Page, from 1.'],
        'itemsPerPage' => ['type' => 'integer', 'description' => 'Records per page (default 20).'],
    ];

    /** @param array<string, mixed> $operation */
    public static function key(array $operation): string
    {
        return $operation['method'] . ' ' . $operation['path'];
    }

    /** @param array<string, mixed> $operation */
    public static function access(array $operation): string
    {
        return $operation['method'] === 'GET' && ($operation['write'] ?? false) !== true ? 'read' : 'write';
    }

    /**
     * @param array<string, mixed> $operation
     * @return array<string, mixed>
     */
    public static function line(array $operation): array
    {
        $params = self::shortNames(self::params($operation));
        $more = count($params) - self::MAX_PARAMS_IN_LINE;

        return array_filter([
            'operation' => self::key($operation),
            'about' => self::about($operation),
            'access' => self::access($operation),
            'params' => implode(', ', array_slice($params, 0, self::MAX_PARAMS_IN_LINE)) . ($more > 0 ? " and {$more} more" : ''),
            'body' => implode(', ', array_keys((array) ($operation['body']['properties'] ?? []))),
        ], static fn (string $text): bool => $text !== '');
    }

    /**
     * @param array<string, mixed> $operation
     * @return array<string, mixed>
     */
    public static function full(array $operation): array
    {
        $params = self::params($operation);
        $example = ['operation' => self::key($operation), 'params' => self::examples(array_filter($params, static fn (array $schema): bool => $schema['required']))];
        if (is_array($operation['body'] ?? null)) {
            $properties = (array) ($operation['body']['properties'] ?? []);
            $example['body'] = self::examples(array_intersect_key($properties, array_flip((array) ($operation['body']['required'] ?? []))));
        }

        return array_filter([
            'operation' => self::key($operation),
            'about' => self::about($operation),
            'access' => self::access($operation),
            'params' => $params,
            'body' => $operation['body'] ?? null,
            'example' => array_filter($example),
        ]);
    }

    /**
     * @param array<string, mixed> $operation
     * @return array<string, array<string, mixed>> path and query parameters by name, each with "required"
     */
    public static function params(array $operation): array
    {
        $required = (array) ($operation['required'] ?? []);
        $params = [];
        preg_match_all('/\{([^}]+)\}/', $operation['path'], $matches);
        foreach ($matches[1] as $name) {
            $params[$name] = ($operation['params'][$name] ?? ['type' => 'string']) + ['required' => true];
        }
        $query = (array) ($operation['query'] ?? []);
        if ($operation['kind'] === 'rest' && $operation['collection']) {
            $query += self::PAGINATION;
        }
        foreach ($query as $name => $schema) {
            // "status" and "status[]" are the same filter: a list in the plain one is sent the same way.
            if (!str_ends_with($name, '[]') || !isset($query[substr($name, 0, -2)])) {
                $params += [$name => $schema + ['required' => in_array($name, $required, true)]];
            }
        }

        return $params;
    }

    /**
     * Required first, sorting last, and "date[after], date[before]" as "date[after|before]".
     *
     * @param array<string, array<string, mixed>> $params
     * @return list<string>
     */
    private static function shortNames(array $params): array
    {
        $required = [];
        $plain = [];
        $groups = [];
        foreach ($params as $name => $schema) {
            if ($schema['required']) {
                $required[] = $name . ' (required)';
            } elseif (preg_match('/^(.+)\[(.+)\]$/', $name, $parts) === 1) {
                $groups[$parts[1]][] = $parts[2];
            } elseif (!isset(self::PAGINATION[$name])) {
                $plain[] = $name;
            }
        }
        $sort = $groups['order'] ?? [];
        unset($groups['order']);
        foreach ($groups as $name => $options) {
            $plain[] = $name . '[' . implode('|', $options) . ']';
        }

        return [...$required, ...$plain, ...($sort === [] ? [] : ['order[field]=asc|desc to sort'])];
    }

    /** @param array<string, mixed> $operation */
    private static function about(array $operation): string
    {
        $resource = $operation['resource'] . ($operation['keywords'] !== '' ? " ({$operation['keywords']})" : '');

        return trim((string) $operation['description']) ?: match ($operation['method']) {
            'GET' => $operation['collection'] ? "Lists {$resource}." : "One {$resource} by id.",
            'POST' => "Creates {$resource}.",
            'DELETE' => "Deletes {$resource}.",
            default => "Changes {$resource}.",
        };
    }

    /**
     * @param array<string, array<string, mixed>> $schemas
     * @return array<string, mixed>
     */
    private static function examples(array $schemas): array
    {
        return array_map(static fn (array $schema): mixed => $schema['enum'][0] ?? match ($schema['type'] ?? null) {
            'integer' => max(1, (int) ($schema['minimum'] ?? 1)),
            'number' => 9.9,
            'boolean' => true,
            'array' => [],
            default => '1',
        }, $schemas);
    }
}
