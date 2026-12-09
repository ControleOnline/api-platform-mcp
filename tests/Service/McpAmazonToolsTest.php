<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

use ControleOnline\Service\McpAmazonProviderInterface;
use ControleOnline\Service\McpBusinessTools;
use ControleOnline\Service\McpServerService;
use PHPUnit\Framework\TestCase;

final class McpAmazonToolsTest extends TestCase
{
    public function testToolsAreHiddenWithoutProvider(): void
    {
        $names = $this->listNames(new McpServerService(false, null, new McpBusinessTools()));

        self::assertNotContains('amazon_status', $names);
    }

    public function testReadOnlyServerListsReadToolsOnlyAndRejectsWrites(): void
    {
        $provider = new RecordingAmazonProvider();
        $service = new McpServerService(true, null, new McpBusinessTools(amazonProvider: $provider));
        $names = $this->listNames($service);

        foreach (['amazon_status', 'amazon_list_orders', 'amazon_get_order', 'amazon_get_listing', 'amazon_get_inventory', 'amazon_get_feed'] as $read) {
            self::assertContains($read, $names);
        }
        foreach (McpBusinessTools::AMAZON_WRITE_TOOLS as $write) {
            self::assertNotContains($write, $names);
            $response = $this->call($service, $write, ['company_id' => 7, 'sku' => 'SKU-1', 'quantity' => 3]);
            self::assertArrayHasKey('error', $response);
        }
        self::assertSame([], $provider->calls);
    }

    public function testWritableServerDispatchesWithValidatedArguments(): void
    {
        $provider = new RecordingAmazonProvider();
        $service = $this->writableService($provider);

        self::assertContains('amazon_sync_stock', $this->listNames($service));
        $response = $this->call($service, 'amazon_update_listing_quantity', ['company_id' => 7, 'sku' => ' SKU-1 ', 'quantity' => 3]);
        self::assertSame(['updateListingQuantity', 7, 'SKU-1', 3], json_decode($response['result']['content'][0]['text'], true));

        $response = $this->call($service, 'amazon_list_orders', ['company_id' => 9, 'created_after' => '2026-12-01', 'limit' => 10]);
        self::assertSame(['listOrders', 9, '2026-12-01', null, 10, []], json_decode($response['result']['content'][0]['text'], true));
    }

    public function testInvalidArgumentsNeverReachProvider(): void
    {
        $provider = new RecordingAmazonProvider();
        $service = $this->writableService($provider);

        foreach ([
            ['amazon_status', []],
            ['amazon_status', ['company_id' => '7']],
            ['amazon_update_listing_quantity', ['company_id' => 7, 'sku' => 'A']],
            ['amazon_update_listing_quantity', ['company_id' => 7, 'sku' => 'A', 'quantity' => -1]],
            ['amazon_update_listing_price', ['company_id' => 7, 'sku' => 'A', 'amount' => 0]],
            ['amazon_list_orders', ['company_id' => 7, 'limit' => 500]],
            ['amazon_get_order', ['company_id' => 7]],
        ] as [$tool, $arguments]) {
            self::assertArrayHasKey('error', $this->call($service, $tool, $arguments), $tool);
        }
        self::assertSame([], $provider->calls);
    }

    public function testChatNeverExposesAmazonWrites(): void
    {
        $blocked = (new \ReflectionClassConstant(\ControleOnline\Service\McpChatToolbox::class, 'BLOCKED_TOOLS'))->getValue();

        foreach (McpBusinessTools::AMAZON_WRITE_TOOLS as $write) {
            self::assertContains($write, $blocked);
        }
    }

    private function writableService(RecordingAmazonProvider $provider): McpServerService
    {
        $writes = $this->createStub(\ControleOnline\Service\McpWriteOperationProviderInterface::class);

        return new McpServerService(false, null, new McpBusinessTools(writeProvider: $writes, amazonProvider: $provider));
    }

    private function listNames(McpServerService $service): array
    {
        return array_column($service->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])['result']['tools'], 'name');
    }

    private function call(McpServerService $service, string $name, array $arguments): array
    {
        return $service->handle([
            'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => $arguments],
        ]);
    }
}

final class RecordingAmazonProvider implements McpAmazonProviderInterface
{
    public array $calls = [];

    public function getStatus(int $companyId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function listOrders(int $companyId, ?string $createdAfter = null, ?string $nextToken = null, int $limit = 50, array $statuses = []): array { return $this->record(__FUNCTION__, [$companyId, $createdAfter, $nextToken, $limit, $statuses]); }
    public function getOrder(int $companyId, string $orderId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function importOrders(int $companyId, ?string $createdAfter = null, int $limit = 20): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function searchListings(int $companyId, ?string $pageToken = null, int $pageSize = 20): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getListing(int $companyId, string $sku): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function searchCatalog(int $companyId, string $keywords): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getInventory(int $companyId, array $skus = [], ?string $nextToken = null): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function updateListingQuantity(int $companyId, string $sku, int $quantity): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function updateListingPrice(int $companyId, string $sku, float $amount, string $currency = 'BRL'): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function syncStock(int $companyId, array $skus = [], int $limit = 500): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getFeed(int $companyId, string $feedId): array { return $this->record(__FUNCTION__, func_get_args()); }

    private function record(string $method, array $arguments): array
    {
        $this->calls[] = [$method, ...$arguments];

        return [$method, ...$arguments];
    }
}
