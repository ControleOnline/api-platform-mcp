<?php

declare(strict_types=1);

namespace ControleOnline\Mcp\Tests\Service;

use ControleOnline\Service\McpKnowledgeBase;
use ControleOnline\Service\McpKnowledgeMediaWiki;
use ControleOnline\Service\McpKnowledgeWordPress;
use PHPUnit\Framework\TestCase;

/** Knowledge base sources (app-community#1805): MediaWiki and WordPress, with the public link of each article. */
final class McpKnowledgeSourcesTest extends TestCase
{
    /** @var list<array{string, string, array<string, mixed>}> */
    private array $calls = [];

    public function testMediaWikiSearchIsAnonymousAndLinksEachPageOverHttps(): void
    {
        $wiki = new McpKnowledgeMediaWiki($this->http(fn (): array => ['query' => ['search' => [
            ['title' => 'Project/CRM - Editar contato de cliente', 'snippet' => 'Editar o <span class="searchmatch">contato</span>'],
        ]]]), 'https://ajuda.controleonline.com');

        $hits = $wiki->search('contato', 5);

        self::assertSame('https://ajuda.controleonline.com/index.php?title=Project%2FCRM_-_Editar_contato_de_cliente', $hits[0]['url']);
        self::assertSame('Editar o contato', $hits[0]['snippet']);
        self::assertSame('https://ajuda.controleonline.com/api.php', $this->calls[0][1]);
        self::assertSame('text', $this->calls[0][2]['query']['srwhat']);
        self::assertSame([], array_filter($this->calls, static fn (array $c): bool => ($c[2]['form_params']['action'] ?? '') === 'login'), 'no login without an account');
    }

    public function testMediaWikiLinksFollowTheWikisFriendlyUrls(): void
    {
        $wiki = new McpKnowledgeMediaWiki($this->http(fn (array $o): array => ($o['query']['meta'] ?? '') === 'siteinfo'
            ? ['query' => ['general' => ['articlepath' => '/wiki/$1']]]
            : ['query' => ['search' => [['title' => 'Project/CRM - Editar contato'], ['title' => 'Ajuda:Pedidos']]]]), 'https://ajuda.controleonline.com');

        $hits = $wiki->search('contato', 5);

        self::assertSame('https://ajuda.controleonline.com/wiki/Project/CRM_-_Editar_contato', $hits[0]['url']);
        self::assertSame('https://ajuda.controleonline.com/wiki/Ajuda:Pedidos', $hits[1]['url']);
        self::assertCount(1, array_filter($this->calls, static fn (array $c): bool => ($c[2]['query']['meta'] ?? '') === 'siteinfo'), 'asked once');
    }

    public function testMediaWikiIgnoresAnArticlePathPointingElsewhere(): void
    {
        $wiki = new McpKnowledgeMediaWiki($this->http(fn (array $o): array => ($o['query']['meta'] ?? '') === 'siteinfo'
            ? ['query' => ['general' => ['articlepath' => '//evil.example/$1']]]
            : ['query' => ['search' => [['title' => 'Pedidos']]]]), 'https://ajuda.controleonline.com');

        self::assertSame('https://ajuda.controleonline.com/index.php?title=Pedidos', $wiki->search('x', 1)[0]['url']);
    }

    public function testMediaWikiFallsBackToTitleSearch(): void
    {
        $wiki = new McpKnowledgeMediaWiki($this->http(fn (array $o): array => ['query' => ['search' =>
            $o['query']['srwhat'] === 'title' ? [['title' => 'Pedidos']] : []]]), 'https://ajuda.controleonline.com/api.php');

        self::assertSame('Pedidos', $wiki->search('Pedidos', 5)[0]['title']);
        // Text search, title search, then the wiki's link format (siteinfo).
        self::assertCount(3, $this->calls);
    }

    public function testMediaWikiLogsInWhenTheCompanyGaveAnAccount(): void
    {
        $wiki = new McpKnowledgeMediaWiki($this->http(fn (array $o): array => match (true) {
            ($o['query']['type'] ?? '') === 'login' => ['query' => ['tokens' => ['logintoken' => 't']]],
            ($o['form_params']['action'] ?? '') === 'login' => ['login' => ['result' => 'Success']],
            default => ['query' => ['search' => []]],
        }), 'https://ajuda.controleonline.com', 'bot@mcp', 'secret');

        $wiki->search('x', 1);

        self::assertSame('bot@mcp', $this->calls[1][2]['form_params']['lgname']);
    }

    public function testWordPressSearchesPagesAndPostsAndReadsTheArticleText(): void
    {
        $site = new McpKnowledgeWordPress($this->http(fn (array $o, string $url): mixed => match (true) {
            str_ends_with($url, '/pages') => [['id' => 5, 'title' => ['rendered' => 'Planos &amp; preços'], 'link' => 'https://controleonline.com/planos/',
                'excerpt' => ['rendered' => '<p>Conheça os planos</p>']]],
            str_ends_with($url, '/posts') => [],
            str_ends_with($url, '/pages/5') => ['id' => 5, 'title' => ['rendered' => 'Planos'], 'link' => 'https://controleonline.com/planos/',
                'content' => ['rendered' => '<h2>Básico</h2><p>R$ 10</p>']],
            default => null,
        }), 'https://controleonline.com/', 'editor', 'app pass');

        $hits = $site->search('planos', 5);
        $article = $site->get('pages:5');

        self::assertSame(['id' => 'pages:5', 'title' => 'Planos & preços', 'url' => 'https://controleonline.com/planos/', 'snippet' => 'Conheça os planos'], $hits[0]);
        self::assertSame('https://controleonline.com/wp-json/wp/v2/pages', $this->calls[0][1]);
        self::assertSame(['editor', 'app pass'], $this->calls[0][2]['auth']);
        self::assertStringContainsString('R$ 10', $article['text']);
    }

    public function testWordPressRejectsAnIdThatDidNotComeFromTheSearch(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new McpKnowledgeWordPress($this->http(fn (): array => []), 'https://controleonline.com'))->get('users:1');
    }

    public function testMediaWikiCategoryFilterDropsPagesOutsideTheChosenCategories(): void
    {
        $wiki = new McpKnowledgeMediaWiki($this->http(fn (array $o): array => isset($o['query']['clcategories'])
            ? ['query' => ['pages' => [
                '1' => ['title' => 'Embarcador/Ofertas', 'categories' => [['title' => 'Category:Embarcador']]],
                '2' => ['title' => 'Motorista/App'],
            ]]]
            : ['query' => ['search' => [['title' => 'Embarcador/Ofertas'], ['title' => 'Motorista/App']]]]),
            'https://wiki.frethical.com', '', '', ['Categoria:Embarcador']);

        $titles = array_column($wiki->search('ofertas', 5), 'title');

        self::assertSame(['Embarcador/Ofertas'], $titles);
        self::assertSame('Category:Embarcador', $this->calls[1][2]['query']['clcategories']);
    }

    public function testWordPressSearchesOnlyTheChosenPostTypesAndListsContentTypes(): void
    {
        $site = new McpKnowledgeWordPress($this->http(fn (array $o, string $url): array => str_ends_with($url, '/types')
            ? ['page' => ['rest_base' => 'pages', 'name' => 'Páginas'], 'wp_knowledge' => ['rest_base' => 'knowledge', 'name' => 'Diretrizes'],
                'docs' => ['rest_base' => 'docs', 'name' => 'Docs'], 'attachment' => ['rest_base' => 'media', 'name' => 'Mídia'],
                'wp_template' => ['rest_base' => 'templates', 'name' => 'Modelos']]
            : []), 'https://controleonline.com', '', '', ['docs']);

        $site->search('x', 5);
        $options = array_column($site->options(), 'value');

        self::assertSame(['https://controleonline.com/wp-json/wp/v2/docs'], array_column(array_slice($this->calls, 0, 1), 1));
        self::assertCount(1, array_filter($this->calls, static fn (array $c): bool => str_contains($c[1], '/wp/v2/docs')));
        self::assertSame(['pages', 'knowledge', 'docs'], $options);
        $this->expectException(\InvalidArgumentException::class);
        $site->get('pages:1');
    }

    public function testAnswerAlwaysEndsWithTheLinkOfTheArticleUsed(): void
    {
        $kb = new class (null, static fn (): array => ['status' => 200, 'body' => null]) extends McpKnowledgeBase {
            /** @param list<string> $read @param list<string> $found */
            public function remember(array $read, array $found): void
            {
                $this->readLinks = $read;
                $this->searchLinks = $found;
            }
        };

        $kb->remember(['https://ajuda/a'], ['https://ajuda/b']);
        self::assertSame("Passo a passo.

Artigo: https://ajuda/a", $kb->withLinks('Passo a passo.'));

        $kb->remember(['https://ajuda/a'], []);
        self::assertSame('Veja https://ajuda/a', $kb->withLinks('Veja https://ajuda/a'), 'already there');

        $kb->remember([], ['https://ajuda/b', 'https://ajuda/c']);
        self::assertSame("Ok.

Artigo: https://ajuda/b", $kb->withLinks('Ok.'), 'only searched: best hit');

        self::assertSame('Sem base.', $kb->withLinks('Sem base.'), 'links are reset after each answer');
    }

    public function testToolsAreDeclared(): void
    {
        self::assertSame(McpKnowledgeBase::NAMES, array_column(McpKnowledgeBase::definitions(), 'name'));
    }

    /** @param callable(array<string, mixed>, string): mixed $answer */
    private function http(callable $answer): callable
    {
        return function (string $method, string $url, array $options) use ($answer): array {
            $this->calls[] = [$method, $url, $options];

            return ['status' => 200, 'body' => $answer($options, $url)];
        };
    }
}
