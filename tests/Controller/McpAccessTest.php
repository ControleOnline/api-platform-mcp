<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Controller;

use ControleOnline\Controller\McpChatController;
use ControleOnline\Controller\McpChatVoiceController;
use ControleOnline\Controller\McpController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/** A 401 ends the session in the app: only for requests without a valid session (#210). */
final class McpAccessTest extends TestCase
{
    /** @return iterable<string, array{class-string, string, string}> */
    public static function endpoints(): iterable
    {
        yield 'mcp' => [McpController::class, '__invoke', 'POST'];
        yield 'chat' => [McpChatController::class, 'chat', 'POST'];
        yield 'providers' => [McpChatController::class, 'providers', 'GET'];
        yield 'config' => [McpChatController::class, 'getConfig', 'GET'];
        yield 'save config' => [McpChatController::class, 'saveConfig', 'PUT'];
        yield 'knowledge options' => [McpChatController::class, 'knowledgeOptions', 'POST'];
        yield 'instructions' => [McpChatController::class, 'getInstructions', 'GET'];
        yield 'save instructions' => [McpChatController::class, 'saveInstructions', 'PUT'];
        yield 'handoff' => [McpChatController::class, 'handoff', 'POST'];
        yield 'default' => [McpChatController::class, 'setDefault', 'PUT'];
        yield 'assign' => [McpChatController::class, 'assign', 'POST'];
        yield 'voice' => [McpChatVoiceController::class, 'get', 'GET'];
    }

    /** @param class-string $class */
    #[DataProvider('endpoints')]
    public function testAuthenticatedUserWithoutRoleIsForbidden(string $class, string $action, string $method): void
    {
        $response = $this->call($class, $action, $method, authenticated: true);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertFalse($response->headers->has('WWW-Authenticate'));
        self::assertStringContainsString('permiss', (string) json_decode((string) $response->getContent(), true)['error']);
    }

    /** @param class-string $class */
    #[DataProvider('endpoints')]
    public function testMissingSessionIsUnauthorized(string $class, string $action, string $method): void
    {
        $response = $this->call($class, $action, $method, authenticated: false);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame($class === McpController::class, $response->headers->has('WWW-Authenticate'));
    }

    /** @param class-string $class */
    private function call(string $class, string $action, string $method, bool $authenticated): Response
    {
        $checker = $this->createStub(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willReturnCallback(
            static fn (mixed $attribute): bool => $attribute === 'IS_AUTHENTICATED_FULLY' && $authenticated
        );
        // The guard answers before any service is used.
        $reflection = new \ReflectionClass($class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('authorizationChecker')->setValue($controller, $checker);

        return $controller->{$action}(Request::create('/mcp', $method));
    }
}
