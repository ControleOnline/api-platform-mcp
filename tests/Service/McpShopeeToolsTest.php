<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

use ControleOnline\Service\McpBusinessTools;
use ControleOnline\Service\McpServerService;
use ControleOnline\Service\McpShopeeProviderInterface;
use PHPUnit\Framework\TestCase;

final class McpShopeeToolsTest extends TestCase
{
    private const READ_TOOLS = ['shopee_status', 'shopee_list_items', 'shopee_get_item', 'shopee_list_orders', 'shopee_get_order', 'shopee_get_tracking_number'];

    public function testToolsAreHiddenWithoutProvider(): void
    {
        $service = new McpServerService(false, null, new McpBusinessTools());

        self::assertNotContains('shopee_status', $this->listNames($service));
        self::assertArrayHasKey('error', $this->call($service, 'shopee_status', ['company_id' => 7]));
    }

    public function testReadOnlyServerListsReadToolsOnlyAndRejectsWrites(): void
    {
        $provider = new RecordingShopeeProvider();
        $service = new McpServerService(true, null, new McpBusinessTools(shopeeProvider: $provider));
        $names = $this->listNames($service);

        foreach (self::READ_TOOLS as $read) {
            self::assertContains($read, $names);
        }
        foreach (McpBusinessTools::SHOPEE_WRITE_TOOLS as $write) {
            self::assertNotContains($write, $names);
            $response = $this->call($service, $write, ['company_id' => 7, 'item_id' => 1, 'stock' => 3, 'price' => 9.9, 'item_name' => 'X']);
            self::assertArrayHasKey('error', $response, $write);
        }
        self::assertSame([], $provider->calls);
    }

    public function testEveryToolHasStrictSchemaRequiringCompany(): void
    {
        foreach (McpBusinessTools::shopeeDefinitions(true) as $definition) {
            self::assertFalse($definition['inputSchema']['additionalProperties'], $definition['name']);
            self::assertContains('company_id', $definition['inputSchema']['required'], $definition['name']);
        }
    }

    public function testWritableServerDispatchesWithValidatedArguments(): void
    {
        $provider = new RecordingShopeeProvider();
        $service = $this->writableService($provider);

        self::assertContains('shopee_sync_stock', $this->listNames($service));

        $response = $this->call($service, 'shopee_update_stock', ['company_id' => 7, 'item_id' => 100, 'stock' => 3]);
        self::assertSame(['updateStock', 7, 100, 0, 3], $this->decode($response));

        $response = $this->call($service, 'shopee_update_price', ['company_id' => 7, 'item_id' => 100, 'model_id' => 21, 'price' => 49]);
        self::assertSame(['updatePrice', 7, 100, 21, 49], $this->decode($response));

        $response = $this->call($service, 'shopee_list_orders', ['company_id' => 9, 'created_from' => '2026-12-01', 'page_size' => 10, 'status' => 'ready_to_ship']);
        self::assertSame(['listOrders', 9, '2026-12-01', null, null, 10, 'READY_TO_SHIP'], $this->decode($response));

        $response = $this->call($service, 'shopee_update_item', ['company_id' => 7, 'item_id' => 100, 'item_name' => ' Camiseta ']);
        self::assertSame(['updateItem', 7, 100, ['item_name' => 'Camiseta']], $this->decode($response));
    }

    public function testInvalidArgumentsNeverReachProvider(): void
    {
        $provider = new RecordingShopeeProvider();
        $service = $this->writableService($provider);

        foreach ([
            ['shopee_status', []],
            ['shopee_status', ['company_id' => '7']],
            ['shopee_get_item', ['company_id' => 7]],
            ['shopee_get_item', ['company_id' => 7, 'item_id' => '100']],
            ['shopee_update_stock', ['company_id' => 7, 'item_id' => 100]],
            ['shopee_update_stock', ['company_id' => 7, 'item_id' => 100, 'stock' => -1]],
            ['shopee_update_price', ['company_id' => 7, 'item_id' => 100, 'price' => 0]],
            ['shopee_update_item', ['company_id' => 7, 'item_id' => 100]],
            ['shopee_list_orders', ['company_id' => 7, 'page_size' => 500]],
            ['shopee_list_orders', ['company_id' => 7, 'status' => 'DELETED']],
            ['shopee_list_items', ['company_id' => 7, 'statuses' => ['ANY']]],
            ['shopee_get_order', ['company_id' => 7]],
            ['shopee_sync_stock', ['company_id' => 7, 'limit' => 5000]],
        ] as [$tool, $arguments]) {
            self::assertArrayHasKey('error', $this->call($service, $tool, $arguments), $tool . ' ' . json_encode($arguments));
        }
        self::assertSame([], $provider->calls);
    }

    public function testChatNeverExposesShopeeWrites(): void
    {
        $blocked = (new \ReflectionClassConstant(\ControleOnline\Service\McpChatToolbox::class, 'BLOCKED_TOOLS'))->getValue();

        foreach (McpBusinessTools::SHOPEE_WRITE_TOOLS as $write) {
            self::assertContains($write, $blocked);
        }
    }

    private function writableService(RecordingShopeeProvider $provider): McpServerService
    {
        $writes = $this->createStub(\ControleOnline\Service\McpWriteOperationProviderInterface::class);

        return new McpServerService(false, null, new McpBusinessTools(writeProvider: $writes, shopeeProvider: $provider));
    }

    private function decode(array $response): mixed
    {
        return json_decode($response['result']['content'][0]['text'], true);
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

final class RecordingShopeeProvider implements McpShopeeProviderInterface
{
    public array $calls = [];

    public function getStatus(int $companyId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function listItems(int $companyId, int $offset = 0, int $pageSize = 50, array $statuses = []): array { return $this->record(__FUNCTION__, [$companyId, $offset, $pageSize, $statuses]); }
    public function getItem(int $companyId, int $itemId): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function listOrders(int $companyId, ?string $createdFrom = null, ?string $createdTo = null, ?string $cursor = null, int $pageSize = 50, ?string $status = null): array { return $this->record(__FUNCTION__, [$companyId, $createdFrom, $createdTo, $cursor, $pageSize, $status]); }
    public function getOrder(int $companyId, string $orderSn): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function getTrackingNumber(int $companyId, string $orderSn, ?string $packageNumber = null): array { return $this->record(__FUNCTION__, [$companyId, $orderSn, $packageNumber]); }
    public function importOrders(int $companyId, ?string $createdFrom = null, int $limit = 50): array { return $this->record(__FUNCTION__, [$companyId, $createdFrom, $limit]); }
    public function updateStock(int $companyId, int $itemId, int $modelId, int $stock): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function updatePrice(int $companyId, int $itemId, int $modelId, float $price): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function updateItem(int $companyId, int $itemId, array $fields): array { return $this->record(__FUNCTION__, func_get_args()); }
    public function syncStock(int $companyId, array $skus = [], int $limit = 500): array { return $this->record(__FUNCTION__, [$companyId, $skus, $limit]); }

    private function record(string $method, array $arguments): array
    {
        $this->calls[] = [$method, ...$arguments];

        return [$method, ...$arguments];
    }
}
