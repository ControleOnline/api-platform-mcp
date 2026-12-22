<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use ControleOnline\Entity\People;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;

/**
 * C3PO (api-monitor, c3po.controleonline.com): status and incidents of the monitored services, as read-only MCP
 * tools (api-community#539). Only for the platform super admin. Credentials only on the server: C3PO_API_URL and
 * C3PO_API_KEY (api_key of a C3PO user with the "Sistema" role, sent as the API-KEY header). Off when not configured.
 */
class McpC3poTools implements McpToolProviderInterface
{
    public const COMPANIES = 'c3po_companies';
    public const SERVICES = 'c3po_services';
    public const SERVICE = 'c3po_service';
    public const INCIDENTS = 'c3po_incidents';
    public const NAMES = [self::COMPANIES, self::SERVICES, self::SERVICE, self::INCIDENTS];

    /** @var callable(string, string): array{status: int, body: mixed} */
    private $http;

    public function __construct(private readonly PeopleRoleService $roles, ?callable $http = null)
    {
        $this->http = $http ?? self::request(...);
    }

    public static function enabled(): bool
    {
        return self::env('C3PO_API_URL') !== '' && self::env('C3PO_API_KEY') !== '';
    }

    public function definitions(bool $writeEnabled): array
    {
        if (!self::enabled() || !$this->superAdmin()) {
            return [];
        }
        $company = ['company_id' => ['type' => 'integer', 'description' => 'Company id (c3po_companies).']];
        $schema = static fn (array $properties, array $required = []): array => [
            'type' => 'object',
            'properties' => $properties === [] ? new \stdClass() : $properties,
            'required' => $required,
            'additionalProperties' => false,
        ];

        return [
            [
                'name' => self::COMPANIES,
                'description' => 'Super admin only: C3PO monitor. Monitored companies with total of services and how many are down.',
                'inputSchema' => $schema([]),
            ],
            [
                'name' => self::SERVICES,
                'description' => 'Super admin only: C3PO monitor. Services of a company with status, type, frequency, last check and server warnings; tab=unmonitored lists the unmonitored ones.',
                'inputSchema' => $schema($company + ['tab' => ['type' => 'string', 'enum' => ['monitored', 'unmonitored']]], ['company_id']),
            ],
            [
                'name' => self::SERVICE,
                'description' => 'Super admin only: C3PO monitor. One service in detail: last check, history, alerts, Paperclip incident and /health data (disk, I/O, memory, load, logs, data age).',
                'inputSchema' => $schema($company + ['service_id' => ['type' => 'string', 'description' => 'Service id (c3po_services).']], ['company_id', 'service_id']),
            ],
            [
                'name' => self::INCIDENTS,
                'description' => 'Super admin only: C3PO monitor. Incidents (service down) of a company, or of all companies when company_id is omitted.',
                'inputSchema' => $schema($company),
            ],
        ];
    }

    public function call(string $name, array $arguments, bool $writeEnabled): mixed
    {
        if (!self::enabled()) {
            throw new \InvalidArgumentException('C3PO is not configured on this server.');
        }
        if (!$this->superAdmin()) {
            throw new \InvalidArgumentException('Only the platform super admin may use the C3PO tools.');
        }

        return match ($name) {
            self::COMPANIES => $this->json($this->get('/monitor/companies')),
            self::SERVICES => $this->json($this->get(
                '/monitor/companies/' . self::id($arguments, 'company_id') . '/services'
                . (($arguments['tab'] ?? '') === 'unmonitored' ? '?tab=unmonitored' : '')
            )),
            self::SERVICE => $this->json($this->get(
                '/monitor/companies/' . self::id($arguments, 'company_id') . '/services/' . self::serviceId($arguments)
            )),
            self::INCIDENTS => $this->incidents($arguments),
            default => throw new \InvalidArgumentException("Unknown tool: {$name}"),
        };
    }

    /** @param array<string, mixed> $arguments */
    private function incidents(array $arguments): string
    {
        if (isset($arguments['company_id'])) {
            return $this->json($this->get('/monitor/companies/' . self::id($arguments, 'company_id') . '/incidents'));
        }
        $companies = $this->get('/monitor/companies');
        $list = is_array($companies) ? ($companies['companies'] ?? $companies) : [];
        $all = [];
        foreach (is_array($list) ? $list : [] as $company) {
            if (!is_array($company) || !isset($company['id'])) {
                continue;
            }
            $body = $this->get('/monitor/companies/' . (int) $company['id'] . '/incidents');
            $rows = is_array($body) ? ($body['incidents'] ?? $body) : [];
            foreach (is_array($rows) && array_is_list($rows) ? $rows : [] as $row) {
                $all[] = is_array($row) ? ['company_id' => (int) $company['id']] + $row : $row;
            }
        }

        return $this->json(['incidents' => $all]);
    }

    private function superAdmin(): bool
    {
        $people = $this->roles->getCurrentPeople();

        return $people instanceof People && $this->roles->isSuperAdmin($people);
    }

    private function json(mixed $body): string
    {
        return (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function get(string $path): mixed
    {
        $response = ($this->http)('GET', $path);
        if ($response['status'] < 200 || $response['status'] >= 300) {
            throw new \RuntimeException('C3PO answered HTTP ' . $response['status'] . '.');
        }

        return $response['body'];
    }

    /** @param array<string, mixed> $arguments */
    private static function id(array $arguments, string $key): int
    {
        $value = $arguments[$key] ?? null;
        if ((!is_int($value) && !(is_string($value) && ctype_digit($value))) || (int) $value < 1) {
            throw new \InvalidArgumentException("{$key} must be a positive integer.");
        }

        return (int) $value;
    }

    /** @param array<string, mixed> $arguments */
    private static function serviceId(array $arguments): string
    {
        $id = trim((string) ($arguments['service_id'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9._:-]{1,100}$/', $id) || str_contains($id, '..')) {
            throw new \InvalidArgumentException('service_id is invalid (use c3po_services to find it).');
        }

        return rawurlencode($id);
    }

    /** @return array{status: int, body: mixed} */
    private static function request(string $method, string $path): array
    {
        $options = [
            'timeout' => 20,
            'http_errors' => false,
            'headers' => ['API-KEY' => self::env('C3PO_API_KEY'), 'Accept' => 'application/json', 'User-Agent' => 'ControleOnline-Api'],
        ];
        try {
            $response = (new Client())->request($method, rtrim(self::env('C3PO_API_URL'), '/') . $path, $options);
        } catch (GuzzleException) {
            // The exception message may carry the request (and its headers): never pass it on.
            return ['status' => 0, 'body' => null];
        }

        return ['status' => $response->getStatusCode(), 'body' => json_decode((string) $response->getBody(), true)];
    }

    private static function env(string $key): string
    {
        $value = $_SERVER[$key] ?? $_ENV[$key] ?? getenv($key);

        return is_string($value) ? trim($value) : '';
    }
}
