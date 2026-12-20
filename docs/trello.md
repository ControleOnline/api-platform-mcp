# Integração Trello (api-platform-mcp#166)

O MCP da Controle Online lê e grava nos boards do Trello de cada empresa, pelo app Trello **"Controle Online"**.

## Configuração no servidor

| Env | Uso |
| --- | --- |
| `TRELLO_API_KEY` | API key do app "Controle Online" (Power-Up admin do workspace Controle Online) |
| `TRELLO_API_SECRET` | Secret do app: valida `X-Trello-Webhook` e assina o `state` do OAuth |
| `TRELLO_PUBLIC_URL` | Opcional; padrão `https://api.controleonline.com` |
| `APP_PUBLIC_URL` | Opcional; link "Voltar ao Controle Online" das páginas de retorno |

No app Trello, cadastre em **Allowed origins** `https://api.controleonline.com`, porque o Trello só devolve o token para `return_url` dessa origem.

As rotas `/integrations/trello/oauth/callback` e `/integrations/trello/webhook` precisam estar como `PUBLIC_ACCESS` no firewall da API (`api-community/config/packages/security.yaml`). Elas se autenticam pelo `state` assinado de uso único e, no webhook, pela assinatura, pela chave da empresa e pelo board registrado.

## Autorização (por empresa)

1. A ferramenta `trello_connect_url` (company_id) devolve o link `https://trello.com/1/authorize?...&scope=read,write&expiration=never&callback_method=fragment`, com `return_url` apontando para `https://api.controleonline.com/integrations/trello/oauth/callback?state=<company>.<people>.<ts>.<nonce>.<hmac>`. O `nonce` aleatório fica gravado em `STATE_NONCE`; gerar um link novo invalida o anterior.
2. O Trello devolve o token no fragmento (`#token=...`). O navegador nunca envia o fragmento ao servidor, então o GET do callback serve uma página curta, em pt-BR, que faz um POST do `state` e do `token` para a mesma rota e apaga o fragmento da URL.
3. O POST valida o `state`: HMAC-SHA256 com o secret, idade entre 0 e 30 min, vínculo com a empresa e a pessoa e `nonce` igual ao `STATE_NONCE`. O `nonce` é consumido na hora, então o mesmo `state` só funciona uma vez. Depois confirma o token em `GET /1/members/me` e grava o token como **pendente** (`PENDING_TOKEN`, `PENDING_MEMBER`, `PENDING_PEOPLE`, `PENDING_AT`). O token ativo não muda. O usuário vê uma página em pt-BR, com link de volta ao app, e nunca JSON cru.
4. A pessoa que gerou o link chama `trello_confirm_connection` (company_id, member) em até 30 min, informando o username Trello que aparece como `pending_member` em `trello_status`. Só então o token vira o `TOKEN` ativo da empresa.

> Por que o passo 4: quem aprova no Trello pode não ser quem gerou o link. Sem a confirmação, um usuário da empresa poderia mandar o link para alguém de fora e ligar o Trello dessa pessoa à empresa, ou trocar em silêncio o Trello já conectado (RFC 6749 §10.12). O `state` não prende o navegador, porque o link sai de uma ferramenta MCP, e não de uma sessão web na API.

> Para a REST API pública, o Trello não oferece OAuth 2.0 com troca de código: só o fluxo `/1/authorize`, com token no fragmento (equivalente ao *implicit grant*), e o OAuth 1.0a. Usamos o `/1/authorize`, com `state` assinado no lugar do `state` do OAuth 2.0.

Empresas que já ligaram o Trello como gerenciador de tickets (`TICKET_TRELLO`, app-community#1819) continuam funcionando: `API_KEY` e `TOKEN` dessa config são reaproveitados.

### Config `TRELLO` (privada, por empresa)

| Chave | Descrição |
| --- | --- |
| `TOKEN` | Token ativo do membro (gravado por `trello_confirm_connection`) |
| `MEMBER` | Username do membro conectado |
| `PENDING_TOKEN`, `PENDING_MEMBER`, `PENDING_PEOPLE`, `PENDING_AT` | Autorização recebida pelo callback e ainda não confirmada |
| `STATE_NONCE` | Nonce de uso único do último `trello_connect_url` |
| `WEBHOOK_KEY` | Chave secreta aleatória da empresa na URL do webhook |
| `OPEN_LIST` | Lista que abre chamado; padrão `Ready` |
| `REOPEN_LIST` | Lista que reabre chamado; padrão `Deploy` |
| `BOARDS` | Boards (ids separados por vírgula) cujos eventos a empresa aceita |
| `BOARD`, `WEBHOOK` | Último board e id do webhook registrado por `trello_register_webhook` |

## Ferramentas MCP

Todas recebem `company_id`; o usuário precisa ter acesso à empresa. As de escrita só aparecem quando o servidor não está em modo somente leitura.

| Ferramenta | O que faz |
| --- | --- |
| `trello_status` | Conexão (membro ativo, membro pendente, listas de abertura e reabertura, boards do webhook). Nunca devolve token nem a chave do webhook |
| `trello_connect_url` | Link de autorização do app "Controle Online", de uso único |
| `trello_confirm_connection` | Ativa a autorização pendente; só funciona para quem gerou o link e com o username esperado |
| `trello_boards` / `trello_board` | Boards abertos; um board com listas e labels |
| `trello_cards` / `trello_card` | Cards de uma lista ou de um board; um card com labels, checklists e comentários |
| `trello_create_card` / `trello_update_card` | Cria um card; edita nome, descrição, prazo, concluído ou arquivado |
| `trello_move_card` | Move o card por `list_id` ou `list_name` (ex.: `In Review`) |
| `trello_comment` | Comenta no card |
| `trello_add_checklist` / `trello_set_check_item` | Cria checklist com itens; marca ou desmarca item |
| `trello_add_label` / `trello_create_label` | Põe label no card; cria label no board |
| `trello_register_webhook` | Registra o webhook do board em `.../integrations/trello/webhook?company=<id>&key=<WEBHOOK_KEY>` e adiciona o board a `BOARDS` |

## Webhook

`https://api.controleonline.com/integrations/trello/webhook?company=<id>&key=<WEBHOOK_KEY>`

- `HEAD` (verificação do Trello) → 200.
- `POST`: valida `X-Trello-Webhook` = base64(HMAC-SHA1(corpo + callbackURL, secret)) e responde 401 se for inválido.
- A assinatura só prova que o evento veio do Trello. O secret é o mesmo para todas as empresas, e a key do app é pública. Então qualquer pessoa com token do app consegue registrar um webhook do próprio board apontando para outra empresa, e os eventos chegam assinados. Por isso o evento só é aplicado se: (1) a empresa tiver o Trello conectado; (2) o `key` da URL bater com o `WEBHOOK_KEY` da empresa (`hash_equals`); (3) o board do evento (`model.id` e `action.data.board.id`) estiver em `BOARDS`. Senão, responde 200 `{"action":"ignore"}`.
- As listas do board seguem as colunas do GitHub: Backlog, Ready, Working, In Review, Deploy, Done e Blocked.
  - Card criado em **Ready** ou movido para **Ready**: abre um chamado (`Task` tipo `support`) na empresa. A primeira nota leva o marcador `[trello:<card id>]`, que liga o card ao chamado. Se o card já tiver chamado, ele é reaberto.
  - Card movido para **Deploy**: reabre o chamado ligado.
  - Demais eventos (mover para outras listas, comentário, label, checklist…): nota privada no chamado ligado e notificação ao responsável, em pt-BR, com link do card. Ex.: `Card *X* movido para *In Review* por *Fulano* — https://trello.com/c/...`.
  - Eventos sem card válido, ou de card sem chamado ligado, são ignorados com 200, para o Trello não ficar reenviando.
