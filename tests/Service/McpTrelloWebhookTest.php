<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

use ControleOnline\Service\McpTrelloWebhook;
use PHPUnit\Framework\TestCase;

/** What each Trello event means: open, reopen or notify (api-platform-mcp#166). */
final class McpTrelloWebhookTest extends TestCase
{
    private const CARD = '5f1a2b3c4d5e6f7a8b9c0d1e';

    private static function event(string $type, array $data): array
    {
        return ['action' => ['type' => $type, 'memberCreator' => ['fullName' => 'Fulano'], 'data' => $data + [
            'card' => ['id' => self::CARD, 'name' => 'Erro no PDV', 'shortLink' => 'AbC123'],
        ]]];
    }

    public function testCardCreatedInReadyOpensTask(): void
    {
        $d = McpTrelloWebhook::decide(self::event('createCard', ['list' => ['name' => 'Ready']]));

        self::assertSame('open', $d['action']);
        self::assertSame(self::CARD, $d['card_id']);
        self::assertSame('https://trello.com/c/AbC123', $d['url']);
        self::assertSame('Card *Erro no PDV* criado em *Ready* por *Fulano*', $d['message']);
    }

    public function testCardCreatedElsewhereOnlyNotifies(): void
    {
        self::assertSame('notify', McpTrelloWebhook::decide(self::event('createCard', ['list' => ['name' => 'Backlog']]))['action']);
    }

    public function testCardMovedToReadyOpensAndToDeployReopens(): void
    {
        $ready = McpTrelloWebhook::decide(self::event('updateCard', ['listBefore' => ['name' => 'Backlog'], 'listAfter' => ['name' => 'ready']]));
        $deploy = McpTrelloWebhook::decide(self::event('updateCard', ['listBefore' => ['name' => 'Done'], 'listAfter' => ['name' => 'Deploy']]));
        $review = McpTrelloWebhook::decide(self::event('updateCard', ['listBefore' => ['name' => 'Working'], 'listAfter' => ['name' => 'In Review']]));

        self::assertSame('open', $ready['action']);
        self::assertSame('reopen', $deploy['action']);
        self::assertSame(['notify', 'Card *Erro no PDV* movido para *In Review* por *Fulano*'], [$review['action'], $review['message']]);
    }

    public function testListsComeFromCompanySettings(): void
    {
        $settings = ['OPEN_LIST' => 'Entrada', 'REOPEN_LIST' => 'Reaberto'];

        self::assertSame('open', McpTrelloWebhook::decide(self::event('createCard', ['list' => ['name' => 'Entrada']]), $settings)['action']);
        self::assertSame('notify', McpTrelloWebhook::decide(self::event('createCard', ['list' => ['name' => 'Ready']]), $settings)['action']);
        self::assertSame('reopen', McpTrelloWebhook::decide(self::event('updateCard', ['listAfter' => ['name' => 'Reaberto']]), $settings)['action']);
    }

    public function testCommentAndOtherEventsNotifyInPortuguese(): void
    {
        self::assertSame('*Fulano* comentou no card *Erro no PDV*: resolvido', McpTrelloWebhook::decide(self::event('commentCard', ['text' => 'resolvido']))['message']);
        self::assertSame('Etiqueta adicionada no card *Erro no PDV* por *Fulano*', McpTrelloWebhook::decide(self::event('addLabelToCard', []))['message']);
    }

    public function testEventsWithoutValidCardAreIgnored(): void
    {
        self::assertSame(['action' => 'ignore'], McpTrelloWebhook::decide(['action' => ['type' => 'updateBoard', 'data' => []]]));
        self::assertSame(['action' => 'ignore'], McpTrelloWebhook::decide([]));
        $bad = self::event('createCard', ['list' => ['name' => 'Ready']]);
        $bad['action']['data']['card']['id'] = "x' OR 1=1";
        self::assertSame(['action' => 'ignore'], McpTrelloWebhook::decide($bad));
    }

    private const BOARD = '7b1a2b3c4d5e6f7a8b9c0d1e';
    private const OTHER = '8c1a2b3c4d5e6f7a8b9c0d1e';
    private const KEY = '0123456789abcdef0123456789abcdef0123456789abcdef';

    private static function boardEvent(string $board): array
    {
        $event = self::event('createCard', ['list' => ['name' => 'Ready'], 'board' => ['id' => $board]]);

        return $event + ['model' => ['id' => $board]];
    }

    public function testEventOfRegisteredBoardWithCompanyKeyIsAuthorized(): void
    {
        self::assertTrue(McpTrelloWebhook::authorized(['WEBHOOK_KEY' => self::KEY, 'BOARDS' => self::OTHER . ',' . self::BOARD], self::boardEvent(self::BOARD), self::KEY));
        // BOARD alone (saved before BOARDS existed) is also honoured.
        self::assertTrue(McpTrelloWebhook::authorized(['WEBHOOK_KEY' => self::KEY, 'BOARD' => self::BOARD], self::boardEvent(self::BOARD), self::KEY));
    }

    public function testSignedEventFromAnotherBoardIsNotAuthorized(): void
    {
        $settings = ['WEBHOOK_KEY' => self::KEY, 'BOARDS' => self::BOARD];

        self::assertFalse(McpTrelloWebhook::authorized($settings, self::boardEvent(self::OTHER), self::KEY));
        $mixed = self::boardEvent(self::BOARD);
        $mixed['action']['data']['board']['id'] = self::OTHER;
        self::assertFalse(McpTrelloWebhook::authorized($settings, $mixed, self::KEY));
        self::assertFalse(McpTrelloWebhook::authorized($settings, self::event('createCard', ['list' => ['name' => 'Ready']]), self::KEY), 'event without board');
    }

    public function testWrongMissingOrUnregisteredWebhookKeyIsNotAuthorized(): void
    {
        $event = self::boardEvent(self::BOARD);

        self::assertFalse(McpTrelloWebhook::authorized(['WEBHOOK_KEY' => self::KEY, 'BOARDS' => self::BOARD], $event, ''));
        self::assertFalse(McpTrelloWebhook::authorized(['WEBHOOK_KEY' => self::KEY, 'BOARDS' => self::BOARD], $event, strrev(self::KEY)));
        self::assertFalse(McpTrelloWebhook::authorized(['BOARDS' => self::BOARD], $event, ''), 'company never registered a webhook');
        self::assertFalse(McpTrelloWebhook::authorized(['WEBHOOK_KEY' => self::KEY], $event, self::KEY), 'company without boards');
    }

    public function testMaliciousShortLinkIsNotTurnedIntoLink(): void
    {
        $event = self::event('commentCard', ['text' => 'x']);
        $event['action']['data']['card']['shortLink'] = 'evil.com/../x';

        self::assertSame('', McpTrelloWebhook::decide($event)['url']);
    }
}
