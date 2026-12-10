# Histórico local e desacoplamento da conexão WhatsApp

> **Data:** 2026-12-10
> **Estado:** decisões funcionais aprovadas; implementação e homologação pendentes.
> **Escopo:** WhatsApp, chat e persistência de mensagens no chAIt. Cloudflare R2 adiado.
> **Precedência:** substitui B-06 e os trechos dos documentos anteriores que definem histórico exclusivamente na UAZAPI, cache persistente de mensagens no navegador ou dependência da conexão para operações locais. Os guias atuais descrevem o comportamento implantado, não este plano.

## 1. Objetivo e fronteiras

O PostgreSQL será a fonte de verdade do histórico textual e dos metadados das mensagens. O chat deve abrir rapidamente e funcionar mesmo com WhatsApp desconectado ou UAZAPI indisponível, mantendo autorização, atribuição e regras de automação existentes. A UAZAPI é transporte e fonte de reconciliação limitada, não dependência de leitura do histórico local.

Não haverá importação em massa, varredura periódica de chats/históricos, migração de históricos existentes, novos serviços, R2 ou armazenamento permanente de binários. Uma migration estrutural aditiva do Laravel será necessária caso não exista tabela apropriada. A mídia continua no provedor, sob demanda. Sem alterações visuais abrangentes.

## 2. Registro de decisões

| ID | Decisão | Estado |
|---|---|---|
| HL-01 | PostgreSQL mantém textos, legendas e metadados de mensagens, sem expiração automática até exclusão autorizada. | Aprovada |
| HL-02 | Chat e ações exclusivamente locais independem de conexão WhatsApp; somente comunicação externa depende do provedor. | Aprovada |
| HL-03 | Histórico inicial e paginação de 50 mensagens locais; sincronização assíncrona apenas ao abrir conversa, intervalo mínimo de 60 s por conversa, até 100 mensagens externas por abertura elegível, uma sincronização simultânea por workspace, prioridade inferior aos envios/recebimentos. | Aprovada |
| HL-04 | Webhooks e Reverb mantêm estado da conexão; verificação remota assíncrona a cada 5 min apenas em workspaces ativos nos últimos 15 min; diagnóstico por necessidade e pareamento temporário; distribuir carga, deduplicar e distinguir desconexão de indisponibilidade. | Aprovada |
| HL-05 | Uma tabela e serviço central de persistência; registrar entradas, saídas humanas, fluxos, IA e celular (conversas conhecidas), sincronizações e estados; aproveitar projeção atual de threads. | Aprovada |
| HL-06 | Remover cache persistente de mensagens em IndexedDB; manter cache de sessão limitado em memória, sem remover outros dados necessários. | Aprovada |
| HL-07 | Manter referências/metadados de mídia, baixar sob demanda da UAZAPI; indicar arquivo indisponível quando expirado. R2 adiado. | Aprovada |

As definições de engenharia abaixo foram delegadas pelo responsável pelo produto; são propostas de implementação ajustáveis mediante evidências, não comprovação de código ou capacidade em produção.

## 3. Base atual verificada no GitHub (main)

- [RequireConnectedChat](../../app/Http/Middleware/RequireConnectedChat.php) protege rotas de conversas com permissões, mas também chama ChatConnectionAccess.
- [ChatConnectionAccess](../../app/Services/Chat/ChatConnectionAccess.php) usa cache de 15 s e consulta status da UAZAPI de modo síncrono quando necessário. Falhas e concorrência podem bloquear operações locais.
- [UazapiChatController](../../app/Http/Controllers/Workspace/UazapiChatController.php) consulta histórico remoto e mídia; possui caminhos diretos e assíncronos conforme configuração. A leitura usa offset externo, limite de 100 por página e ContactReset.
- [ChatController](../../app/Http/Controllers/Chat/ChatController.php) encaminha operações; a lista de threads é local. O endpoint chat-access também usa ChatConnectionAccess conforme [rotas](../../routes/web.php).
- [InboundEvents](../../app/Services/Chat/InboundEvents.php) aceita payload sanitizado em inbox durável com deduplicação. [ProcessInboundEvent](../../app/Jobs/Chat/ProcessInboundEvent.php) projeta threads, processa mensagens e recibos e publica eventos depois do commit; ainda não persiste histórico completo. Também publica connection.changed.
- [ChatProjection](../../app/Services/Chat/ChatProjection.php) concentra projeção local; [ContactReset](../../app/Services/Contacts/ContactReset.php) fornece lock de identidade e cutoff de exclusão.
- [ChatOperations](../../app/Services/Chat/ChatOperations.php) e [ProcessChatOperation](../../app/Jobs/Chat/ProcessChatOperation.php) processam envios, histórico remoto, leitura, mídia e transporte de fluxos. Preservar confirmação pendente e correlação por track_id.
- [config/chat.php](../../config/chat.php) já define limites de transporte de 8 chamadas/s e 2 simultâneas por conexão, capacidade por workspace e retenção temporária de 24 h. Não confundir page_size existente da lista com paginação de mensagens.
- [Guia operacional atual](../operacao/chat-realtime.md) descreve PostgreSQL, Redis/Horizon, Reverb, inbox, cache IndexedDB e recuperação de jobs. Não foi feita medição de produção nem revisão exaustiva dos pontos de polling no frontend.

## 4. Arquitetura mínima

```text
WhatsApp / UAZAPI
  -> webhook autenticado -> inbox durável -> Horizon
  -> transação: mensagem + projeção de thread + regras atuais (quando evento vivo)
  -> commit -> Reverb
Abrir conversa -> PostgreSQL (50 recentes) -> interface
  -> solicitar reconciliação limitada em fila, sem bloquear
  -> UAZAPI (até 100) -> upsert histórico -> commit -> Reverb
Paginar histórico -> PostgreSQL apenas
Status de conexão -> estado local; webhook e verificação em fila atualizam
```

Não duplicar inbox, sistema de operações, mecanismo de autorização ou tabela de threads. Um serviço central (nome sugerido MessagePersistenceService) normaliza e persiste conteúdo vindo de todos os caminhos, reutilizando o serializer/adaptador atual quando aplicável. Separar explicitamente eventos vivos de sincronização histórica.

## 5. Persistência e identidade

Antes de criar schema, inspecionar migrations/modelos reais e reutilizar tabela compatível se houver. Campos mínimos sugeridos: id, workspace_id, thread_id, uazapi_connection_id, external_message_id, track_id, direction, type, body, status, sent_at, metadados mínimos de mídia, created_at, updated_at. ID externo e track_id podem inicialmente ser nulos conforme o estágio de envio. Não persistir payload bruto, base64, chaves de mídia, tokens, URL temporária como referência permanente ou arquivos.

- Identidade canônica: validar o contrato real de id/messageid/key.id na UAZAPI e mapear aliases; restringir unicidade pelo escopo de conexão/conversa quando necessário. Índice único para identidade externa não nula e unicidade/correlação de track_id no escopo correto; não deduplicar por texto/horário. Conciliar registros provisórios e IDs definitivos atomicamente, inclusive quando webhook chega antes da resposta.
- Índice composto para paginação por workspace/thread e sent_at/id; cursor estável por (sent_at,id), ordem decrescente na consulta e cronológica na exibição. Não usar offset externo para paginação local. Validar plano de execução com volume representativo.
- Persistir conteúdo, tipo, autor/direção, legenda e data do provedor quando válidos. Para status, não regredir read/played para delivered/sent nem substituir texto ou metadados conhecidos por campos ausentes. Tratar falha explícita, confirmação incerta, atualizações fora de ordem e recibo antes da mensagem; preferir mecanismo existente e cobertura de testes a nova infraestrutura. Não inventar autoria, confirmação ou timestamp.
- Escopar todas as consultas e writes por tenant/workspace, thread e conexão. Preservar permissões e revalidar visibilidade quando publicar pelo Reverb. Jobs recebem IDs, não corpos.
- Persistência inbound e projeção na transação existente antes de limpar o inbox; se falhar, recuperar via mecanismos atuais. Não disparar automação duas vezes em retry ou em mensagem histórica. Não gravar mensagem real como enviada antes de confirmação do provedor; se houver timeout, manter confirmation_pending e correlacionar sem reenvio automático. Não confundir envio aceito com entregue.
- Cobrir envio humano, direto e assíncrono, transporte dos fluxos, IA e respostas pelo aparelho para threads elegíveis. Manter regra de descoberta de contatos atual: sincronização não cria chats, não altera marco de ativação, não inicia atendimento ou fluxos. Auditar cada caminho de envio antes de liberar.
- Exclusão autorizada de contato/conversa remove mensagens conforme política e preserva cutoff existente; jobs/webhooks atrasados não podem recriar histórico excluído. Respeitar ContactReset sob o mesmo lock e checar vínculo atual antes de gravar.
- Histórico sem expiração automática não significa retenção irrevogável. Revisar política de privacidade, exclusão de contas, backups criptografados, acesso de suporte, logs e direitos dos titulares antes da ativação. Monitorar crescimento do banco; não definir prazo de eliminação legal sem avaliação específica.

## 6. Leitura e sincronização sob demanda

1. Ao abrir thread autorizada, responder com até 50 mensagens locais (mesmo offline), metadados de paginação e estado local de sincronização, mantendo versões de leitura e sem consultar UAZAPI na requisição. Exibir estado vazio verdadeiro ou histórico ainda não sincronizado sem confundir os dois.
2. Solicitar sincronização apenas na abertura explícita elegível (não em polling, scroll, envio, atualização de lista, refresh de status ou eventos Reverb). Usar operação assíncrona existente ou job pequeno dedicado, com IDs e locks Redis por thread/conexão e limite de uma em execução por workspace. Cooldown compartilhado de 60 s medido a partir de início aceito; se já existir pendência, não duplicar. Não bloquear trabalhador esperando lock/cota.
3. Consultar uma página de até 100 mensagens recentes com o limitador atual; não fazer loop de páginas nem importar contatos. Verificar vínculo, autorização aplicável, geração da conexão e cutoff novamente antes do upsert, sem manter transação/lock PostgreSQL durante HTTP externo. Se desconectado, pular; se indisponível, preservar dados e estado, usar backoff limitado. Não reenfileirar indefinidamente.
4. Mesclar em lote idempotente, sem alterar regras de descoberta, contagem de não lidas, status humano, campos, sequência/fluxos, gatilhos, nem ordenação da lista por mera sincronização histórica. A projeção da última mensagem permanece comandada pela lógica de eventos vivos; snapshots/recibos atrasados não regridem prévia ou timestamp. Qualquer correção excepcional da projeção requer evidência de que não conflita com estado mais recente.
5. Após commit, reutilizar eventos Reverb existentes ou notificar de forma compacta que a thread foi reconciliada; frontend mescla apenas a conversa correspondente ou refaz uma única leitura local. Evitar publicar 100 eventos redundantes quando uma notificação agrupada basta. Se a aba fechou, o próximo acesso lê o banco. Não fazer nova chamada externa em fallback.
6. Scroll para antigas consulta páginas locais, inclusive durante falhas externas. Não garantir recuperação de lacunas antigas: uma abertura recupera apenas a janela disponível do provedor, até 100 mensagens. A interface deve dizer quando o histórico anterior não está disponível; não prometer histórico completo retroativo.
7. Remover IndexedDB apenas para conteúdo/cache persistente de mensagens, incluindo limpeza de dados legados na atualização. Preservar lista/rascunhos e outros usos existentes quando necessários; não persistir texto em novos caches de navegador. Cache em memória limitado, isolado por sessão/workspace e descartado ao trocar workspace, sair ou revogar acesso. Sugestão inicial: últimas 5 conversas e até 100 mensagens por conversa, mantendo janela ativa de rolagem controlada; ajustar em teste.

## 7. Conexão e disponibilidade

- Separar autorização (sempre exigida) de conectividade. Refatorar RequireConnectedChat e ChatConnectionAccess: leitura de estado local, sem HTTP síncrono em nenhuma rota local, inclusive chat-access. Não eliminar verificações de membership/visibilidade; testar todas as rotas e estados.
- Lista, histórico, edição, notas, atribuição/transferência e finalização continuam disponíveis offline. Ações exclusivamente locais não fazem chamadas externas. Envio, download remoto, sincronização, leitura no WhatsApp e demais operações de transporte dependem da disponibilidade; distinguir leitura local da confirmação remota conforme contrato atual e não apresentar como confirmado o que não foi.
- Usar estado persistido de UazapiConnection e campo de disponibilidade/última confirmação se necessário; Redis apenas para coordenação e estado transitório. Estados do vínculo (connected/disconnected/connecting) e saúde do provedor (available/unavailable/unknown) não são equivalentes. Timeout/429/5xx não alteram o último estado confirmado para disconnected; registrar falha/última tentativa, mostrar indisponibilidade, reagendar com backoff. Atualizar por webhook e publicar connection.changed somente quando houver mudança relevante. Uma resposta antiga de polling não deve sobrescrever webhook mais recente.
- Verificar conexão em fila no máximo a cada 5 min por conexão de workspace ativo (usuário com atividade autenticada nos últimos 15 min). Registrar atividade de forma agregada e limitada no Redis; não gravar cada request no banco, não considerar polling de fundo como atividade humana. Scheduler distribui jobs com jitter e limite global de despacho, sem enumerar todos os tenants inativos. Usar lock por conexão e dedupe compartilhados. Sem chamadas periódicas para inativos.
- Diagnóstico manual autorizado e falhas relevantes podem solicitar checagem assíncrona deduplicada, sem tempestade de retries; preservar pareamento QR temporário e encerrar checagens ao concluir/expirar. Não fazer preflight remoto a cada envio; resultado do transporte e eventos orientam reconciliação.
- Não criar polling novo por aba/atendente. O frontend usa estado local e Reverb; em reconexão do socket faz refresh local de estado quando necessário, sem nova checagem remota automática. Identificar timers, guards e watchers em frontend antes de alterar, preservando revogação de acesso.

## 8. Limites e observabilidade

| Parâmetro | Valor inicial |
|---|---|
| Página de histórico local | 50 |
| Página externa por abertura elegível | 100 (uma chamada) |
| Cooldown da conversa | 60 s |
| Sincronizações simultâneas por workspace | 1 |
| Verificação de conexão ativa | 300 s |
| Janela de atividade | 900 s |
| Limite remoto já existente por conexão | 8 chamadas/s; 2 simultâneas |

Centralizar limites em config/chat.php sem mudar sem necessidade os demais parâmetros. Respeitar cotas atuais da UAZAPI em todos os novos caminhos. Sincronização e saúde usam capacidade de baixa prioridade no Horizon existente, com limite global configurável inicial conservador (por exemplo 2 jobs ativos de baixa prioridade, a calibrar), sem ocupar os workers de inbound/automations/AI. Envios e recebimentos não esperam sincronização. Aplicar jitter, backoff com Retry-After e tentativas limitadas; evitar fila acumulada de tarefas obsoletas. Não adicionar novos serviços ou workers sem medição. Não segurar locks DB durante rede.

Medir com dados sintéticos e homologação: p50/p95 de abrir chat, listar e paginar, requests UAZAPI por tipo/conexão, idade e profundidade das filas, espera de envio/inbound, sincronizações evitadas, falhas de conexão, volume e índices do PostgreSQL. Sem texto de mensagens nem tokens nos logs. Meta inicial de engenharia: zero chamadas remotas no caminho síncrono das operações locais; abrir e paginar com p95 <= 300 ms de backend em carga representativa (meta, não garantia de produção); sem regressão significativa nas filas de envio/inbound frente ao baseline. Registrar ambiente, volume e resultados e ajustar antes do rollout.

## 9. Implementação incremental e reversão

1. Desacoplar conectividade e autorização; reduzir polling frontend; testes offline e de permissões.
2. Criar schema aditivo e serviço de persistência; plugar inbox/recibos e todos os caminhos de envio; testar concorrência e exclusão. Começar a capturar mensagens antes de mudar leitura.
3. Alterar endpoint de histórico para paginação local e remover dependência de histórico remoto na abertura. Ajustar cache em memória e limpar IndexedDB legado; preservar UX existente.
4. Habilitar sincronização limitada na abertura e estado de saúde em fila; testar Reverb, cooldown e prioridades.
5. Homologar privacidade, backups, métricas, carga e operação com UAZAPI real autorizada. Liberar gradualmente por configuração/coorte, com flags separadas para persistência/leitura/sync quando úteis. Verificar modos direto e realtime existentes, sem depender de flag que esteja desativada em produção.
6. Reverter leitura/sync por flag se necessário, sem apagar tabela ou mensagens; manter captura se íntegra e preservar leitura offline. Não fazer rollback destrutivo de schema nem reenvio de mensagens incertas. Documentar limitações do fallback remoto e evitar retornar à verificação síncrona global.

## 10. Critérios de aceite

- [ ] Operações locais autorizadas funcionam com WhatsApp desconectado/UAZAPI fora do ar e geram zero HTTP externo.
- [ ] Usuários sem acesso e IDs de outro tenant/workspace/thread permanecem bloqueados, inclusive offline, em jobs e broadcasts.
- [ ] Uma abertura exibe 50 mensagens locais sem esperar a sincronização; scroll só usa PostgreSQL; cursor sem duplicatas com timestamps iguais e chegadas concorrentes.
- [ ] Uma abertura elegível agenda no máximo uma página externa de 100; várias abas/atendentes e alternância rápida não contornam cooldown ou capacidade; não há importação geral.
- [ ] Recebimento, envio humano, fluxo, IA e celular persistem uma única mensagem por identidade; webhook duplicado/retry e corrida resposta x webhook não duplicam.
- [ ] Recibos antes/depois da mensagem, atualizações fora de ordem e timeout não regridem status nem provocam reenvio automático.
- [ ] Sincronizar mensagens históricas não dispara fluxos, altera não lidas ou reordena indevidamente a lista; não descobre contatos.
- [ ] Exclusão autorizada e cutoff impedem ressurreição após job/webhook/sincronização atrasados.
- [ ] Mídias preservam tipo e referência, só baixam quando necessárias; 410/expiração não exclui mensagem e mostra arquivo indisponível.
- [ ] Webhook atualiza conexão em tempo real; falhas externas preservam último estado confirmado; checagem assíncrona não sobrescreve evento mais novo.
- [ ] Workspaces ativos recebem verificação limitada; inativos não recebem; QR temporário e diagnóstico continuam funcionais; sem polling remoto a cada aba.
- [ ] IndexedDB não mantém mensagens antigas/novas após atualização; cache em memória é limitado e isolado.
- [ ] Inbox só é limpo depois de persistência e consumidores; recovery não perde dados aceitos silenciosamente, falhas/expiração são observáveis.
- [ ] Testes de carga simulam concorrência, picos de webhooks, indisponibilidade, rate limit e alternância rápida; registrar baseline e resultados.
- [ ] Política de privacidade, exclusões, backups e documentação operacional revisados antes de ativação.

## 11. Entregáveis e pendências

Documento é especificação aprovada para planejamento; não foram aplicadas migrations, alterado runtime, executados testes ou feitos envios reais. Verificar schema, normalização de IDs UAZAPI, frontend (incluindo timers e IndexedDB), capacidade de workers e comportamento da versão contratada durante implementação. Atualizar README, guia de operação, integração, multiatendimento, interface e testes com evidência do comportamento realmente entregue. Cloudflare R2 permanece fora de escopo; futura implementação poderá usar as referências já persistidas, mediante decisão independente.
