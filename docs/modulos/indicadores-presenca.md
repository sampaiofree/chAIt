# Indicadores de presença no WhatsApp

Implementação local: 11/12/2026. Homologação na instalação e no aparelho pendente.

O elemento **Atraso** do bloco Conteúdo oferece **Mostrar no WhatsApp**: Nenhum indicador (padrão), Digitando... ou Gravando áudio.... A espera continua de 3 a 10 segundos, com padrão de 3. O tempo do indicador ocupa a própria espera; não adiciona outro atraso ao envio. O último atraso também pode anteceder o próximo bloco.

```json
{"id":"delay-1","kind":"delay","seconds":5,"presence":"composing"}
```

`presence` é opcional: `none`, `composing` ou `recording`. Versões sem o campo permanecem silenciosas, sem migração de grafos publicados. Normalização e importação/exportação preservam o campo. `paused` pertence somente ao controle interno.

A IA inicia digitação no processamento efetivo da abertura e das respostas, antes da OpenAI. A espera pelo lead, o debounce, a fila e a espera de confirmação de ferramentas não iniciam presença. Chamadas sucessivas de ferramentas reutilizam a presença válida. Após envio de mídia, a próxima fase de processamento reativa digitação. Texto pronto segue pelo transporte existente, sem espera artificial.

Recursos de áudio são identificados pelo MIME validado por `FlowMedia`, iniciando gravação antes do envio real. O caminho direto usa `AiActionService`; o diferido, inclusive fallback de quota, usa o worker `ProcessChatOperation`. Enfileirar a operação não inicia gravação. Não foi acrescentado intervalo mínimo: é necessário homologar sua visibilidade antes de escolher um valor. Não há TTS, alterações no áudio nem mudanças no rastreamento, tentativa única e reconciliação.

## Coordenação e falhas

`UazapiClient::sendPresence` usa `POST /message/presence`, token da conexão, timeout de 2 segundos e o controle de quota existente. A chamada não passa pela persistência de mensagens. Falhas são acessórias, não disparam retentativas de envio.

`FlowPresence` mantém leases transitórios no cache compartilhado já utilizado pelo runtime (Redis no ambiente com workers), por workspace/conexão/contato. Um lock de cache serializa transições; nenhum novo lock de banco cobre HTTP. Cada lease identifica execução, sessão, proprietário, fase, geração e prazo. Cancelamentos com token antigo não afetam o sucessor. Estado inacessível ou lock ocupado inibem a chamada acessória.

O atraso agenda a continuação pelo `resume_at` absoluto antes da chamada de presença, enviando somente a duração restante. A IA usa o orçamento restante da rodada de 150 segundos com margem de 3 segundos, limitado também pela expiração da sessão e pelo máximo de 300 segundos do provedor. Gravação usa o timeout de transporte de 25 segundos com margem de 3, respeitando o orçamento no caminho direto. Não há heartbeat: essa janela cobre o orçamento da fase; uma nova fase só inicia uma nova lease se a anterior não estiver válida.

A limpeza ocorre no `finally` do processamento/envio e por `StopFlowPresence` na fila `automations`, com token e revalidação. Pausa, término da execução e limpeza de sessão inibem/encerram leases inválidos. A duração finita no provedor limita a presença mesmo em crash ou indisponibilidade da fila/cache. Não são criadas tabelas, mensagens no histórico ou rotinas globais de polling.

A [documentação oficial da UAZAPI](https://docs.uazapi.com/openapi-bundled.json), operação `sendPresence`, descreve `composing`, `recording`, `paused`, duração máxima de 300000 ms, renovação interna a cada 10 segundos e cancelamento pelo envio ao mesmo chat. O contrato publicado não certifica a instalação contratada.

## Homologação pendente

Em número de teste autorizado, verificar duração visual, cancelamento por envio, `paused`, digitação entre ferramentas, áudio direto/diferido e renovação interna. Não foram enviados WhatsApps reais nos testes automatizados.

O endpoint recebe telefone internacional. A implementação aceita número e converte JID telefônico `@s.whatsapp.net` para número, sem heurística. LIDs, grupos e outros identificadores são ignorados pela presença até que haja contrato validado para a instalação; o transporte de mensagens mantém seu comportamento existente.
