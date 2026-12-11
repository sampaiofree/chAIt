# Histórico local e conexão WhatsApp

Implementado em 10/12/2026. Este contrato substitui B-06 e as descrições anteriores de histórico exclusivo na UAZAPI, bloqueio do chat por conexão e cache de histórico no IndexedDB. Vale com `CHAIT_REALTIME_ENABLED=true` ou `false`.

## Dados e leitura

A migration `2026_12_10_000001_add_local_chat_history` amplia a tabela `messages` existente. Preserva os campos legados de Meta, torna `phone_number_id` opcional e adiciona conexão UAZAPI, texto, identificadores do WhatsApp/provedor e `track_id`. Três restrições únicas delimitadas por conexão/conversa protegem as identidades. O índice de workspace, conversa, data e ID atende à paginação.

`MessagePersistenceService` concentra captura por webhook, retorno de texto/menu/mídia, fluxos, IA, sincronização e confirmações. O lock transacional de `ContactReset`, seguido do lock da conversa, serializa identidades concorrentes e protege exclusões. IDs correlacionados podem unir registros de intenção, confirmação e retorno do provedor; conteúdo e horário nunca são critérios de deduplicação. Confirmações antecipadas ficam sem data de envio e não aparecem como mensagens vazias. Estados confirmados não regridem com eventos atrasados.

O endpoint `GET /workspaces/{workspace}/conversations/{thread}/messages` retorna até 50 mensagens locais em ordem cronológica, `next_cursor` e `read_version`. O cursor combina `sent_at` e ID interno. `track_id` consulta somente o banco. Lista e contadores continuam usando a projeção de `threads`.

Ao receber `history.synced` ou reabrir uma conversa em cache, a interface reconcilia o intervalo já carregado por `window_cursor`, em uma leitura limitada a 1.000 mensagens. Isso inclui mensagens recuperadas entre páginas e atualiza o cursor mesmo quando a paginação estava esgotada. A posição de leitura e mensagens recebidas durante a consulta são preservadas. Leituras da mesma visita são serializadas; notificações repetidas são agrupadas e respostas de visitas anteriores são descartadas. Ao atingir o limite da janela, a ação de mensagens recentes permite voltar ao trecho atual.

A interface envia `sync=1` ao escolher/abrir a conversa. Atualização da lista, envio, recebimento, Reverb e paginação não solicitam sincronização. `SyncChatHistory` consulta uma única página de até 100 mensagens da conversa existente. Revalida usuário, workspace, conexão e visibilidade ao executar; não cria contatos/conversas, não modifica atendimento/não lidas e não chama automações. O HTTP ocorre fora de transações. Respostas que chegam depois da exclusão são descartadas.

Não existe expiração automática do histórico. Excluir um contato remove as mensagens pelas relações existentes; os marcos de exclusão impedem a reintrodução por trabalhos atrasados. A reversão da migration é intencionalmente não destrutiva.

## Origem e atendimento humano

O retorno de envio pelo chAIt marca `metadata.sent_by_app=true` na intenção local antes do transporte. Webhooks, recibos e sincronização preservam essa marca ao correlacionar os IDs; nenhum campo recebido do provedor pode criá-la. A presença de um registro em `messages`, por si só, não identifica a origem.

Somente uma saída com `wasSentByApi` explicitamente falso, sem identificador de rastreamento nem marca interna de envio, aciona o controle humano do WhatsApp. Flags ausentes, nulas ou inválidas e tracking sem comprovação preservam o atendimento e as pausas, inclusive quando o texto contém `#`. Uma intenção do aplicativo ainda sem IDs confirmados na mesma conversa também torna a origem ambígua, protegendo o intervalo entre chegada do webhook e retorno do envio. Enquanto essa incerteza não for resolvida, abertura/finalização explícitas pelo chAIt continuam disponíveis. Isso também vale com captura desativada; nesse caso não há a evidência adicional dos registros locais. Não há inferência por texto ou horário.

Para mensagens manuais confirmadas, a regra vigente permanece: qualquer ocorrência de `#`, inclusive em legenda, finaliza o atendimento e libera pausas humanas e manuais. Mensagens do cliente não executam esse comando. Envio humano pelo chAIt continua seguindo a atribuição existente, independentemente da classificação dos ecos do provedor.

## Estados da sincronização

O retorno distingue `history_sync_status`: `not_requested`, `pending`, `synced`, `failed`, `disabled`, `disconnected` e `unknown`. É o estado da consulta recente, não a garantia de histórico completo. Sem mensagens locais, a interface diferencia busca pendente, consulta concluída sem resultados e ausência de dados armazenados. Falhas preservam o histórico e permitem solicitar nova atualização, respeitando o cooldown existente.

Os estados usam somente metadados de cache por workspace/conexão/conversa, com validade de um dia; perda do cache volta a informação para desconhecida/não solicitada. Uma solicitação pendente há mais de três minutos é apresentada como falha recuperável. Não há nova tabela nem sincronização em cascata. Se uma consulta não altera mensagens, `history.sync_status` informa o solicitante sem recarregar histórico ou contadores. Alterações de mensagens continuam usando `history.synced`.

`history_limited` indica que a página recuperada alcançou o limite configurado. Um retorno menor, ou o fim de `next_cursor`, não comprova que o provedor mantém todo o histórico. A interface informa essa limitação sem confundir falha de paginação local com indisponibilidade remota.

## Mídias e navegador

O histórico guarda referência estável pelos IDs do provedor/WhatsApp, legenda, nome, MIME e duração quando presentes. Não guarda payload completo, URLs temporárias, base64, binários, tokens ou chaves de mídia. O endpoint autorizado de mídia continua verificando a conversa antes de consultar o provedor. Arquivos expirados preservam o restante da mensagem e exibem “Arquivo indisponível.”

As imagens são solicitadas perto da área visível (margem de 160 px), com até duas buscas simultâneas. Imagens fora desse intervalo não entram na fila. O espaço reservado reduz deslocamentos da leitura; áudio e documentos continuam sob demanda.

Falhas temporárias retornam 503 e mostram uma ação de nova tentativa, com intervalo mínimo de cinco segundos. Atualizações do histórico não repetem automaticamente uma busca que falhou. Uma renovação automática da URL é permitida por tentativa; falha repetida exige ação do usuário. Resposta 410 ou download confirmado sem URL indica indisponibilidade. O cache dessas referências permanece somente em memória, limitado a 500 entradas.

O banco IndexedDB `chait-chat-cache`, utilizado exclusivamente pelo cache antigo do chat, é removido ao carregar o módulo. Outros bancos não são alterados. O cache em memória usa até cinco históricos, cada um com até 100 mensagens, e até dez listas. A conversa ativa usa uma janela de até 1.000 mensagens; ao consultar páginas mais antigas, o botão de mensagens recentes recarrega a página atual do banco. Sessão, workspace e revogação de acesso limpam as cópias locais. Rascunhos e preferências de sessão continuam disponíveis.

## Conexão e atividade

Neste ciclo, a varredura do agendador permanece inalterada. A substituição por um índice de workspaces ativos depende de métricas representativas do tempo de execução, registros examinados e custo das consultas ao cache. Os números hipotéticos de volume não justificam a mudança por si só.

O middleware mantém autorização e visibilidade, sem exigir WhatsApp conectado. `chat-access` separa `allowed` (acesso local) de `send_allowed`. Notas, contatos, transferência, finalização, lista e histórico permanecem locais. Envio, leitura no WhatsApp, mídia remota e sincronização dependem do provedor.

`connection` e `status` retornam dados locais. Webhooks atualizam a conexão e publicam Reverb após o commit. `provider_availability` é `available`, `unavailable` ou `unknown`; erro de rede/429/5xx preserva o último estado confirmado do WhatsApp. Revisão monotônica e horário de aceitação impedem que uma consulta atrasada sobrescreva um webhook mais novo.

Navegação autenticada, operações humanas e `POST /workspaces/{workspace}/activity` atualizam atividade no cache Redis. O dashboard envia esse sinal somente após teclado/clique, no máximo uma vez por minuto. Polling de listas, `chat-access`, status e eventos do Reverb não renovam atividade. Workspaces ativos nos últimos 15 minutos são elegíveis para a verificação complementar, limitada a uma por conexão a cada cinco minutos, com atraso aleatório de 1–45 segundos. Jobs obsoletos ou de workspaces inativos são descartados. Falhas usam backoff progressivo até uma hora; contenção local de cota não altera a disponibilidade do provedor.

O diagnóstico manual continua restrito a administradores. Após gerar QR Code, a tela pode consultar diagnóstico a cada cinco segundos por até dois minutos; fora desse período, atualiza somente dados locais.

## Filas e configurações

Redis, Horizon, scheduler e Reverb existentes são suficientes. Configure `CACHE_STORE=redis` e mantenha `schedule:run`/`schedule:work` e Horizon ativos.

| Configuração em `config/chat.php` | Variável de ambiente | Padrão |
| --- | --- | --- |
| `history_capture_enabled` | `CHAT_HISTORY_CAPTURE_ENABLED` | true |
| `history_sync_enabled` | `CHAT_HISTORY_SYNC_ENABLED` | true |
| `history_page_size` | `CHAT_HISTORY_PAGE_SIZE` | 50 |
| `history_sync_limit` | `CHAT_HISTORY_SYNC_LIMIT` | 100 (teto 100) |
| `history_sync_cooldown` | `CHAT_HISTORY_SYNC_COOLDOWN` | 60 s |
| `history_sync_concurrency` | `CHAT_HISTORY_SYNC_CONCURRENCY` | 1 por workspace |
| `connection_check_interval` | `CHAT_CONNECTION_CHECK_INTERVAL` | 300 s |
| `workspace_active_window` | `CHAT_WORKSPACE_ACTIVE_WINDOW` | 900 s |
| `low_priority_concurrency` | `CHAT_LOW_PRIORITY_CONCURRENCY` | 2 globais |

Envios humanos/transportes usam `outbound`, separados de `inbound`, automações, IA e mídia no modo de tempo real. O supervisor `chat-maintenance` atende `history` antes de `connection-checks`, com capacidade própria e limite global Redis compartilhado por todas as instâncias. Há também controle por workspace e unicidade do job enquanto pendente/em execução. Locks são tentados sem espera; contenção libera o worker e reagenda a tarefa. As filas novas usam conexão Redis explícita para nunca executar consulta externa dentro da requisição local, mesmo com `QUEUE_CONNECTION=sync`.

Todas as chamadas do `UazapiClient` usam o gate existente de oito chamadas/segundo e duas simultâneas por conexão, inclusive requisições diretas com tempo real desativado. A cota administrativa permanece separada. `429` respeita `Retry-After` e mantém o cooldown compartilhado. Jobs de histórico expiram operacionalmente após três minutos; verificações após quatro minutos. Não há varredura de mensagens ou contatos.

Na requisição direta, contenção/429 retorna `status=deferred`, HTTP 429 e `Retry-After`; falha transitória de leitura retorna 503. O navegador repete somente adiamentos explícitos, no máximo duas vezes e somente para esperas de até três segundos, preservando o corpo e `track_id`. Não repete timeouts de envio, respostas incertas ou erros genéricos. Um envio adiado antes de aceitação fica `deferred` no histórico; não é confirmação pendente. Fluxos, menus e IA que encontram adiamento no envio direto passam a intenção para `ChatOperations`, com o mesmo tracking e sem nova infraestrutura. A reconciliação não gasta tentativas quando a cota impede a consulta.

Operações diretas em etapas preservam o trabalho já confirmado: configurar webhook não se repete durante a tentativa de conexão seguinte, e a verificação autorizada de mídia vale por até 60 segundos enquanto o download aguarda nova tentativa, vinculada ao workspace/conversa/ID e marco de exclusão. A comprovação é removida após a resposta de download, exigindo nova verificação no próximo acesso. A autorização do usuário é verificada em toda requisição.

Envios cujo resultado é desconhecido ficam em `confirmation_pending`. As operações existentes e a manutenção reconciliam por `track_id`, com no máximo cinco leituras, sem executar novamente o envio. A reconciliação de fluxos/IA também atualiza a cópia local quando recebe uma identidade válida da mesma conversa.

## Implantação e reversão

1. Aplicar a migration aditiva antes de iniciar código/workers novos. Não existe importação de históricos anteriores.
2. Revisar a política de privacidade e a comunicação aos clientes antes de ativar em produção. A página padrão foi atualizada para explicar textos/metadados locais, retenção sem expiração automática, exclusão e dependência de mídia. Agências que usam URL própria precisam atualizar sua política externa. Validar proteção e prazo de expurgo dos backups na infraestrutura contratada.
3. Recarregar configuração, reiniciar Horizon e publicar o frontend correspondente. Recarregar abas antigas para concluir a remoção do IndexedDB.
4. Validar recebimento/envio, recibos, mídia e QR Code com a versão efetivamente contratada da UAZAPI. Os testes locais usam respostas simuladas; não homologam o serviço contratado.
5. Observar `php artisan chat:metrics`, Horizon e crescimento do PostgreSQL antes de alterar capacidade. As métricas incluem quantidade/tamanho do histórico e sincronizações/falhas da última hora, sem texto das mensagens.

Para suspender sincronização, definir `CHAT_HISTORY_SYNC_ENABLED=false` e recarregar configuração/workers. `CHAT_HISTORY_CAPTURE_ENABLED=false` suspende novas capturas sem apagar registros nem restaurar consultas remotas no histórico. Nenhum procedimento de reversão deve apagar `messages`, reenviar resultados incertos ou restaurar o bloqueio síncrono de conexão.

## Validação local

O ciclo de estabilização preserva a arquitetura, a regra do `#` e as alterações de paginação já em andamento. Não acrescenta migrations nem serviços de infraestrutura. Homologação com a UAZAPI contratada e testes de carga permanecem como a etapa seguinte, sem serem substituídos pelos testes simulados abaixo.

Os testes de domínio de IA e Menu isolam a cota das respostas HTTP instantâneas simuladas. O limite real e os adiamentos são exercitados em `ChatRuntimeTest`, `LocalHistoryTest`, `FlowContentButtonTest` e `tests/Concurrency/chat-gate.php`; este último usa Redis e processos independentes, com chaves exclusivas e sem flush global.

- Ciclo concluído em 11/12/2026: suíte PHP completa com 976 testes e 5.604 asserções aprovados, usando PostgreSQL de testes e respostas externas simuladas. Comando: `php -d memory_limit=512M vendor/bin/pest --compact`.
- TypeScript e build aprovados; 42 testes de frontend e 35 cenários de navegador em tempo real aprovados. Inclui paginação/cache, eventos concorrentes, origem ambígua, webhook antes da confirmação de envio, `#`, cotas nos dois modos, mídias sob demanda, recuperação de falhas e estados da sincronização.
- Verificação Redis com processos independentes aprovada: espaçamento compartilhado, limite de duas chamadas simultâneas e liberação de capacidade. Não representa teste de carga.
- Benchmark reproduzível: `php -d memory_limit=512M tests/Performance/local-history.php [arquivo-do-controller-anterior]`. Exige `.env.testing`, banco `chait_test` e Redis; cria/remove schema exclusivo. Nunca consulta a UAZAPI real.
- Resultado inicial: 10.000 mensagens, 100 amostras, p95 de abertura local 5,33 ms e de paginação 3,44 ms. Controller anterior com provedor simulado: 7,56 ms e 100 chamadas externas simuladas; leitura local: zero. A comparação não inclui latência de rede, middleware HTTP completo ou carga concorrente representativa.
- Quatro processos: 80 upserts concorrentes, uma mensagem, estado final `read`; lock Redis observado entre processos.

Resultado bruto: [benchmark de 10/12/2026](../../artifacts/local-history/2026-12-10-benchmark.json). A meta p95 de 300 ms ainda exige ensaio com carga representativa e medição das filas prioritárias no ambiente de homologação. Não aumentar workers com base somente neste microbenchmark.

Registro do ciclo: [validação da estabilização](../../artifacts/local-history/stabilization-validation.json).

Os checks de estilo dos arquivos alterados passam. O lint global ainda aponta problemas preexistentes em arquivos fora desta implementação; não foram feitas correções de estilo em módulos alheios ao escopo.
