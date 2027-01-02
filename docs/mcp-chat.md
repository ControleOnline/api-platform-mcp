# Chat IA (/ai) e atendimento WhatsApp

Issue: ControleOnline/api-platform-mcp#82 · Parent: ControleOnline/app-community#1335

| Classe | Papel |
| --- | --- |
| `McpChatService` | Orquestra: `POST /mcp/chat` grava a pergunta e enfileira `McpChat`; o worker roda a IA, grava a resposta e emite websocket |
| `McpChatLlmClient` | Loop de tool-use (OpenAI-compatible/Grok, Anthropic Messages, Gemini), até 8 rodadas |
| `McpChatToolbox` | Cliente MCP da IA: tools por canal, sempre via MCP e como o usuário da conversa (ver a regra abaixo) |
| `McpChatPrompts` | Prompts por modo e histórico (mensagens de funcionários rotuladas `[Interno]`) |
| `McpChatProviderConfig` | Config `ai-providers` da empresa (chaves mascaradas para a UI) |

## Regra: IA só acessa o MCP

Issue: ControleOnline/app-community#1878.

**A IA (atendimento WhatsApp/e-mail, chat /ai e qualquer IA externa) só acessa o MCP, nada por dentro do sistema.**
Toda capacidade nova vira tool no MCP. É proibido dar à IA acesso direto a serviços, repositórios, banco, clients HTTP ou tokens (GitHub, Paperclip, Jira, n8n...).

**Por quê:** um só ponto de entrada aplica o papel do usuário em toda chamada, mantém as credenciais no servidor (a IA nunca as vê), dá o mesmo conjunto de tools às IAs internas e externas (Claude, ChatGPT) e deixa auditável o que a IA pode fazer.

**Como funciona:** `McpChatToolbox` é o cliente MCP da IA. Ele lista (`tools/list`) e chama (`tools/call`) o `McpServerService` rodando como o usuário da conversa (o próprio contato, em canal verificado), e o MCP decide pelo papel dele. O super admin recebe tudo o que o MCP lhe oferece; os outros contatos, só as tools de leitura de dados.

| Tools MCP | Classe | Papel |
| --- | --- | --- |
| `list_my_companies`, `list_query_datasets`, `query_business_data` | `McpServerService` / `McpBusinessTools` | usuário autenticado (escopo das empresas dele) |
| `find_client`, `create_ticket_for_client` | `McpChatAdminTools` | super admin |
| `github_issues`, `github_issue`, `github_pull_requests`, `github_create_issue`, `github_comment_issue`, `ticket_manager_create_task` | `McpGithubTools` | super admin (token `GITHUB_ISSUES_TOKEN` só no servidor) |
| `paperclip_issues`, `paperclip_issue`, `paperclip_runs`, `paperclip_agents`, `paperclip_comment`, `paperclip_update_issue`, `paperclip_create_issue` | `McpPaperclipTools` | super admin (`PAPERCLIP_URL`/`PAPERCLIP_API_KEY` só no servidor) |

Tools de escrita seguem a política de escrita do MCP e pedem `confirm=true`.

Toda issue que a IA abre no GitHub da ControleOnline passa pelo mesmo tratamento (`McpGithubIssuePublisher`, api-platform-mcp#170): `github_create_issue`, `ticket_manager_create_task` com gerenciador GitHub de dono `ControleOnline` e a revisão semanal (`McpHandoffReviewRoutine`). A issue é criada uma vez (aberta com o mesmo título nas últimas 24 h é reaproveitada), recebe o assignee `gitleandrohub` e entra no Project 1 "Controle Online" com `Status = Backlog` (`McpGithubBoard`). Se o assignee ou o board falhar, a issue é mantida, a resposta da tool (ou `warnings` da rotina) traz o erro, e repetir a mesma criação reaproveita a issue e recupera o que faltou. Jira, Trello, Notion e GitHub de outro dono seguem o próprio fluxo e nunca caem no GitHub da plataforma. Wiki: [Issue aberta pela IA entra no board](https://github.com/ControleOnline/api-platform-mcp/wiki/Issue-da-IA-entra-no-board).

**Como adicionar uma tool nova:**
1. No pacote dono do assunto, crie uma classe que implemente `ControleOnline\Service\McpToolProviderInterface` (autoconfigure a registra no MCP).
2. Em `definitions($writeEnabled)`, devolva só as tools que o usuário atual pode usar (cheque o papel com `PeopleRoleService`) e esconda as de escrita quando `$writeEnabled` for falso.
3. Em `call()`, cheque o papel de novo e lance `InvalidArgumentException` com mensagem para o chamador quando não puder.
4. Credenciais em variáveis de ambiente ou configs privadas do servidor; nunca no resultado da tool. HTTP só com `GuzzleHttp\Client`.
5. Não mexa no `McpChatToolbox`: a IA recebe a tool pelo MCP. As tools de conversa que ainda rodam nele (`classify_task`, `handoff_to_human`, `resolve_ticket`, `register_contact`, pedidos e base de conhecimento) estão sendo levadas ao MCP; não crie outras ali.

## Modos

- **Chat interno** (/ai): só funcionários da empresa selecionada, com a IA **dessa** empresa (fora do escopo → erro). Task `ia` com announce `{"channel":"mcp"}`, privada do autor. Tools MCP somente leitura, executadas como o funcionário (worker usa `Integration.user`). Websocket só para o device que perguntou.
- **Conversa de cliente** (WhatsApp ou e-mail; cliente nunca usa o /ai): a IA responde enquanto `tasks.ai_agent` estiver preenchido. O que a IA escreve é público e sai pela conexão da conversa. Tools: `classify_task` (título e etapa do CRM/suporte) e `handoff_to_human` (ia → relationship/support e remove a IA). Sem acesso a dados internos. Websocket para devices `MANAGER`.
- **Funcionário responde o cliente** no CRM/Suporte (`POST /task_interations`, `visibility: public`): a mensagem vai ao cliente e a IA deixa a conversa.
- **Atribuir IA** (`POST /mcp/chat/assign {task_id, instructions?, provider?}`): coloca a IA num ticket de CRM/suporte; as instruções viram nota interna e a IA faz o primeiro contato (telefone/e-mail do cliente são copiados para o ticket se faltarem).
- **Assumir** (`POST /mcp/chat/handoff {task_id, type}`): funcionário tira a IA do ticket.

## Eventos websocket (`store: websocket`)

`mcp_chat_reply` com `status` `processing|done|error`, `task_id`, `interaction_id`, `user_interaction_id`, `channel`, `handoff`;
`conversation_message` quando chega mensagem do cliente.

## Latência por resposta (api-platform-mcp#206)

Cada resposta grava uma linha `McpChat latency` no log (`info`; `warning` acima de 60 s) com `task`, `interaction`, `channel`, `outcome` (`done|retry|error`), `provider`, `tools` e os ms de cada etapa:

| Campo | Etapa |
| --- | --- |
| `queue_ms` | da mensagem do cliente até o job começar (fila/worker; inclui a espera entre tentativas) |
| `burst_ms` | espera pelo fim das mensagens seguidas do cliente (só conversa de cliente) |
| `context_ms` | pessoa da IA, contato, histórico e provedores |
| `model_ms` | chamada à IA, incluindo as tools |
| `voice_ms` | síntese do áudio, quando a resposta é em voz |
| `send_ms` | gravar a resposta (que a envia ao cliente) e avisar os aparelhos |
| `failed_ms` | da última etapa até a falha, quando `outcome` não é `done` |
| `total_ms` | da mensagem do cliente até o fim |

Meta (api-community#518): p50 < 20 s e p95 < 60 s.

## Correções em relação à 1.0.27

- `Task::setAlterDate` não existia → o worker quebrava após a resposta da IA (nenhuma resposta chegava ao /ai).
- Modelo padrão Claude `claude-sonnet-4` (ID inválido) → `claude-opus-5-5`; `temperature` removido (rejeitado pelos modelos atuais).
- Histórico enviava respostas da IA como `user` e duplicava a pergunta atual.
- Websocket ia para todos os devices da empresa e gravava linhas `Websocket` com `device=null`.
