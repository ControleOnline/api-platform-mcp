<?php

declare(strict_types=1);

namespace ControleOnline\Service;

use ControleOnline\Entity\People;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Trello REST client of the "Controle Online" Trello app (api-platform-mcp#166), one token per company.
 *
 * Server-only env: TRELLO_API_KEY (app key) and TRELLO_API_SECRET (app secret: signs the webhooks and the OAuth
 * state). TRELLO_PUBLIC_URL (default https://api.controleonline.com) builds the callback and webhook URLs.
 *
 * The company token lives in the private config "TRELLO" ({"TOKEN", "MEMBER", "OPEN_LIST", "REOPEN_LIST", "BOARDS",
 * "WEBHOOK_KEY"}), the same per-company JSON bundle pattern of the other integrations.
 *
 * Security (Security review of #166): the app secret and key are shared by every company and the key is public, so
 * neither proves which company an event or a token belongs to. Therefore:
 * - the OAuth state carries a single-use nonce kept in the company config, and the callback only stores the token as
 *   PENDING; it becomes active when the person who started the flow confirms the Trello member (confirm());
 * - webhook URLs carry a random per-company WEBHOOK_KEY and events are accepted only for the registered BOARDS. A company that only connected Trello as its
 * ticket manager (TICKET_TRELLO, app-community#1819) is reused as a fallback.
 */
class McpTrelloClient
{
    public const CONFIG_KEY = 'TRELLO';
    public const LEGACY_CONFIG_KEY = 'TICKET_TRELLO';
    public const API = 'https://api.trello.com/1';
    public const CALLBACK_PATH = '/integrations/trello/oauth/callback';
    public const WEBHOOK_PATH = '/integrations/trello/webhook';
    /** Trello ids are 24 hex chars; short links are 8 alphanumerics. */
    public const ID = '/^[0-9a-fA-F]{24}$/';
    private const STATE_TTL = 1800;
    private const NONCE = '/^[0-9a-f]{32}$/';
    private const HOOK_KEY = '/^[0-9a-f]{48}$/';
    private const NO_PENDING = ['PENDING_TOKEN' => '', 'PENDING_MEMBER' => '', 'PENDING_PEOPLE' => '', 'PENDING_AT' => ''];

    /** @var callable(string, string, array<string, mixed>): array{status: int, body: mixed} */
    private $http;

    public function __construct(
        private readonly ConfigService $configs,
        private readonly EntityManagerInterface $em,
        ?callable $http = null,
    ) {
        $this->http = $http ?? McpTicketManager::request(...);
    }

    public static function appKey(): string
    {
        return self::env('TRELLO_API_KEY');
    }

    public static function enabled(): bool
    {
        return self::appKey() !== '' && self::env('TRELLO_API_SECRET') !== '';
    }

    public static function publicUrl(): string
    {
        return rtrim(self::env('TRELLO_PUBLIC_URL') ?: 'https://api.controleonline.com', '/');
    }

    /**
     * The secret per-company key in the URL is what ties a webhook to the company: anyone holding a Trello token of
     * the shared app gets validly signed events, so the signature alone only proves the event came from Trello.
     */
    public static function webhookUrl(int $companyId, string $hookKey): string
    {
        return self::publicUrl() . self::WEBHOOK_PATH . '?company=' . $companyId . '&key=' . rawurlencode($hookKey);
    }

    /** Random key of the company webhook URL, created once and kept in the private config. */
    public function webhookKey(People $company): string
    {
        $key = $this->settings($company)['WEBHOOK_KEY'] ?? '';
        if (preg_match(self::HOOK_KEY, $key) !== 1) {
            $key = bin2hex(random_bytes(24));
            $this->save($company, ['WEBHOOK_KEY' => $key]);
        }

        return $key;
    }

    public static function validHookKey(string $expected, string $given): bool
    {
        return preg_match(self::HOOK_KEY, $expected) === 1 && hash_equals($expected, $given);
    }

    /** @return array<string, string> raw "TRELLO" config of the company (also when it is not connected) */
    public function settings(?People $company): array
    {
        return self::bundle($this->configs->getConfig($company, self::CONFIG_KEY, true));
    }

    /** @return list<string> boards whose webhook events the company accepts */
    public static function boards(array $settings): array
    {
        $ids = array_merge(explode(',', $settings['BOARDS'] ?? ''), [$settings['BOARD'] ?? '']);

        return array_values(array_unique(array_filter(array_map('trim', $ids), static fn ($id) => preg_match(self::ID, $id) === 1)));
    }

    /**
     * Credentials of the company, or null when it has not connected Trello.
     *
     * @return array{key: string, token: string, settings: array<string, string>}|null
     */
    public function credentials(?People $company): ?array
    {
        $settings = $this->settings($company);
        if (($settings['TOKEN'] ?? '') !== '' && self::appKey() !== '') {
            return ['key' => self::appKey(), 'token' => $settings['TOKEN'], 'settings' => $settings];
        }
        $legacy = self::bundle($this->configs->getConfig($company, self::LEGACY_CONFIG_KEY, true));
        if (($legacy['API_KEY'] ?? '') !== '' && ($legacy['TOKEN'] ?? '') !== '') {
            return ['key' => $legacy['API_KEY'], 'token' => $legacy['TOKEN'], 'settings' => $settings + $legacy];
        }

        return null;
    }

    /**
     * Calls the Trello API with the company credentials.
     *
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $json
     */
    public function call(People $company, string $method, string $path, array $query = [], ?array $json = null): mixed
    {
        $credentials = $this->credentials($company)
            ?? throw new \InvalidArgumentException('Trello is not connected for this company. Use trello_connect_url first.');

        return $this->raw($credentials['key'], $credentials['token'], $method, $path, $query, $json);
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $json
     */
    public function raw(string $key, string $token, string $method, string $path, array $query = [], ?array $json = null): mixed
    {
        if (preg_match('#^/[A-Za-z0-9/_-]+$#', $path) !== 1 || str_contains($path, '..')) {
            throw new \InvalidArgumentException('Invalid Trello path.');
        }
        $options = ['query' => ['key' => $key, 'token' => $token] + $query];
        if ($json !== null) {
            $options['json'] = $json;
        }
        $response = ($this->http)($method, self::API . $path, $options);
        if ($response['status'] < 200 || $response['status'] >= 300) {
            $detail = is_array($response['body']) ? (string) ($response['body']['message'] ?? '') : '';
            throw new \RuntimeException(trim("Trello answered HTTP {$response['status']}. {$detail}"));
        }

        return $response['body'];
    }

    /**
     * Trello authorize URL for the company; the token comes back in the fragment of the callback. A new link replaces
     * the nonce of the previous one, so only the latest link works, and only once.
     */
    public function authorizeUrl(People $company, int $peopleId, ?int $now = null): string
    {
        if (!self::enabled()) {
            throw new \RuntimeException('Trello app is not configured on the server (TRELLO_API_KEY / TRELLO_API_SECRET).');
        }
        $nonce = bin2hex(random_bytes(16));
        $this->save($company, ['STATE_NONCE' => $nonce]);
        $state = self::state((int) $company->getId(), $peopleId, $nonce, $now);
        $returnUrl = self::publicUrl() . self::CALLBACK_PATH . '?state=' . rawurlencode($state);

        return 'https://trello.com/1/authorize?' . http_build_query([
            'key' => self::appKey(),
            'name' => 'Controle Online',
            'scope' => 'read,write',
            'expiration' => 'never',
            'response_type' => 'token',
            'callback_method' => 'fragment',
            'return_url' => $returnUrl,
        ]);
    }

    /** Signed, short-lived state binding the authorization to the company, the person and a single-use nonce. */
    public static function state(int $companyId, int $peopleId, string $nonce, ?int $now = null): string
    {
        $payload = $companyId . '.' . $peopleId . '.' . ($now ?? time()) . '.' . $nonce;

        return $payload . '.' . self::sign('state:' . $payload);
    }

    /** @return array{company: int, people: int, nonce: string}|null */
    public static function verifyState(string $state, ?int $now = null): ?array
    {
        if (preg_match('/^(\d+)\.(\d+)\.(\d+)\.([0-9a-f]{32})\.([A-Za-z0-9_-]+)$/', $state, $m) !== 1 || self::env('TRELLO_API_SECRET') === '') {
            return null;
        }
        $payload = "{$m[1]}.{$m[2]}.{$m[3]}.{$m[4]}";
        $age = ($now ?? time()) - (int) $m[3];
        if (!hash_equals(self::sign('state:' . $payload), $m[5]) || $age < 0 || $age > self::STATE_TTL) {
            return null;
        }

        return ['company' => (int) $m[1], 'people' => (int) $m[2], 'nonce' => $m[4]];
    }

    /** Burns the nonce of the company: true only on the first use of the latest connect link. */
    public function consumeState(People $company, string $nonce): bool
    {
        $current = $this->settings($company)['STATE_NONCE'] ?? '';
        if (preg_match(self::NONCE, $current) !== 1 || !hash_equals($current, $nonce)) {
            return false;
        }
        $this->save($company, ['STATE_NONCE' => '']);

        return true;
    }

    /**
     * Trello webhook signature: base64(HMAC-SHA1(body + callbackURL, app secret)).
     *
     * @see https://developer.atlassian.com/cloud/trello/guides/rest-api/webhooks/#webhook-signatures
     */
    public static function validWebhookSignature(string $body, string $callbackUrl, string $signature): bool
    {
        $secret = self::env('TRELLO_API_SECRET');
        if ($secret === '' || $signature === '') {
            return false;
        }

        return hash_equals(base64_encode(hash_hmac('sha1', $body . $callbackUrl, $secret, true)), $signature);
    }

    /**
     * Validates the token on Trello and keeps it as PENDING in the company "TRELLO" private config. The active token
     * is untouched until confirm(): whoever approved on Trello may not be the person who started the flow.
     *
     * @return array{member: string, name: string}
     */
    public function connect(People $company, string $token, int $peopleId, ?int $now = null): array
    {
        if (preg_match('/^[A-Za-z0-9]{32,128}$/', $token) !== 1) {
            throw new \InvalidArgumentException('Invalid Trello token.');
        }
        $me = $this->raw(self::appKey(), $token, 'GET', '/members/me', ['fields' => 'id,username,fullName']);
        $member = is_array($me) ? (string) ($me['username'] ?? '') : '';
        if ($member === '') {
            throw new \RuntimeException('Trello did not confirm the token.');
        }
        $this->save($company, ['PENDING_TOKEN' => $token, 'PENDING_MEMBER' => $member, 'PENDING_PEOPLE' => (string) $peopleId, 'PENDING_AT' => (string) ($now ?? time())]);

        return ['member' => $member, 'name' => (string) ($me['fullName'] ?? $member)];
    }

    /**
     * Activates the pending token. Only the person who started the flow can do it, within the state TTL, naming the
     * Trello member they expect to have connected.
     */
    public function confirm(People $company, int $peopleId, string $member, ?int $now = null): string
    {
        $s = $this->settings($company);
        $age = ($now ?? time()) - (int) ($s['PENDING_AT'] ?? 0);
        if (($s['PENDING_TOKEN'] ?? '') === '' || (int) ($s['PENDING_PEOPLE'] ?? 0) !== $peopleId || $peopleId < 1 || $age < 0 || $age > self::STATE_TTL) {
            throw new \InvalidArgumentException('There is no pending Trello connection started by you. Use trello_connect_url again.');
        }
        if (mb_strtolower(trim($member)) !== mb_strtolower($s['PENDING_MEMBER'] ?? '')) {
            throw new \InvalidArgumentException('The pending Trello connection belongs to another member. Check trello_status.');
        }
        $this->save($company, ['TOKEN' => $s['PENDING_TOKEN'], 'MEMBER' => $s['PENDING_MEMBER']] + self::NO_PENDING);

        return $s['PENDING_MEMBER'];
    }

    /** @param array<string, string> $values merged into the company "TRELLO" private config */
    public function save(People $company, array $values): void
    {
        // Written directly (not ConfigService::addConfig): the OAuth callback is public, there is no session user.
        $config = $this->configs->discoveryConfig($company, self::CONFIG_KEY);
        $current = json_decode((string) ($config->getConfigValue() ?? ''), true);
        $config->setConfigValue((string) json_encode(array_merge(is_array($current) ? $current : [], $values)));
        $config->setVisibility('private');
        $this->em->persist($config);
        $this->em->flush();
    }

    /** @return array<string, string> */
    private static function bundle(mixed $raw): array
    {
        $settings = [];
        foreach (is_array($raw) ? $raw : [] as $key => $value) {
            if (is_scalar($value)) {
                $settings[strtoupper((string) $key)] = trim((string) $value);
            }
        }

        return $settings;
    }

    private static function sign(string $data): string
    {
        return rtrim(strtr(base64_encode(hash_hmac('sha256', $data, self::env('TRELLO_API_SECRET'), true)), '+/', '-_'), '=');
    }

    private static function env(string $name): string
    {
        $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);

        return is_string($value) ? trim($value) : '';
    }
}
