# Gateway MCP → wiki (MediaWiki) da Controle Online

Issue: ControleOnline/app-community#1805 · Infra: ControleOnline/app-community#1806 (certificado HTTPS)

O MCP (`/mcp`) é o gateway para a API do MediaWiki de `wiki.controleonline.com` (o mesmo da Central de Ajuda).
Quem chama consulta e grava a wiki pelas tools abaixo e **nunca recebe a credencial** do MediaWiki.

## Tools

| Tool | Tipo | O que faz |
| --- | --- | --- |
| `wiki_search` | leitura | Busca por texto (`query`, `limit` ≤ 50); devolve título, trecho, data e tamanho |
| `wiki_get_page` | leitura | Lê uma página: wikitexto, `revision_id`, data/autor da revisão, categorias, URL (texto até 100 000 caracteres, `truncated` indica corte) |
| `wiki_list_pages` | leitura | Lista títulos por `prefix` **ou** `category` (aceita `Categoria:`/`Category:`) |
| `wiki_edit_page` | escrita | Cria ou substitui a página (`title`, `text`, `summary`, `base_revision_id`) |

## Quem vê as tools

- Somente o **super admin** da plataforma (`PeopleRoleCompanyScopeProvider::isUnrestricted()`, via `McpPlatformAdminAwareInterface`). Para os demais usuários as tools não aparecem em `tools/list` e `tools/call` responde `Unknown tool`.
- `wiki_edit_page` só aparece/executa quando o MCP **não** está em modo somente leitura (mesma política de `write_business_data`).
- Sem `MEDIAWIKI_USER`/`MEDIAWIKI_PASSWORD` no servidor, o gateway fica desligado.

## Controle de conflito (escrita)

- Página existente: `base_revision_id` (o `revision_id` lido com `wiki_get_page`) é **obrigatório**. O gateway compara com a revisão atual e recusa qualquer diferença — não usa o merge automático do MediaWiki. A edição também vai com `baserevid` + `nocreate`.
- Página nova (sem `base_revision_id`): vai com `createonly`; se alguém criou a página nesse meio tempo, a escrita é recusada.
- O resumo da edição recebe o prefixo `[MCP] ` e a edição é marcada como `bot`.

## Configuração (somente servidor)

| Variável | Padrão | Observação |
| --- | --- | --- |
| `MEDIAWIKI_API_URL` | `https://wiki.controleonline.com/api.php` | Precisa ser `https://` |
| `MEDIAWIKI_USER` | — | Bot password de uma conta dedicada (`Special:BotPasswords`, ex.: `Conta@mcp`) com permissão de edição |
| `MEDIAWIKI_PASSWORD` | — | Senha do bot password |

## Segurança

- HTTP com Guzzle; validação TLS **sempre ligada** (`verify: true`, sem opção para desligar) e sem seguir redirects. Com o certificado de `wiki.controleonline.com` vencido (#1806) as tools respondem erro até a renovação.
- Todas as chamadas autenticadas usam `assert=user`: se a sessão expirar, o MediaWiki recusa (em vez de executar como anônimo); o gateway faz login de novo e repete uma vez.
- Erros devolvem só mensagens genéricas/códigos da API (ex.: `Wiki login failed`, `Wiki API unavailable (HTTP 0)`); o motivo do login, que pode repetir o nome da conta, nunca é devolvido.

## Classes

| Classe | Papel |
| --- | --- |
| `McpWikiTools` | Definições das tools e chamadas à API do MediaWiki (login, CSRF, leitura, edição) |
| `McpWikiSessionExpired` | Sinaliza `assertuserfailed` para relogar e repetir |
| `McpPlatformAdminAwareInterface` | Diz se o usuário atual é o super admin (implementada por `PeopleRoleCompanyScopeProvider`) |
| `McpServerService` | Expõe as tools em `tools/list`/`tools/call` conforme as regras acima |

Testes: `tests/Service/McpWikiToolsTest.php` (transporte HTTP falso, sem rede).
