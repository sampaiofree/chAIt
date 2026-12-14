# Campanhas — início de fluxos em massa

Implementação local de 14/12/2026, baseada em `campanhas-chait.md` v0.1. UAZAPI real não homologada para campanhas. O módulo permanece com disparos desabilitados por padrão.

## Decisão posterior à especificação

O administrador decidiu **impedir edição, desativação e exclusão do fluxo enquanto houver campanha ativa que o utilize**. Isso inclui campanhas agendadas, na fila, aguardando horário, bloqueadas e pausadas. Conclusão, cancelamento ou exclusão liberam o bloqueio, desde que não exista outra campanha ativa usando o mesmo fluxo.

A campanha guarda a versão publicada na confirmação e o executor continua utilizando seu contrato existente. Como o fluxo selecionado não pode ser alterado durante a campanha, não há divergência de versões entre destinatários. A regra protege o fluxo selecionado; dependências de “Ir para Fluxo” continuam seguindo o contrato existente de resolução da versão publicada do destino. A origem de campanha acompanha os saltos para manter a verificação de autorização.

## Comportamento

- Acesso exclusivamente para proprietário/administrador do workspace, incluindo prévia e relatórios.
- Público congelado por `INSERT … SELECT` em um único snapshot do PostgreSQL na confirmação. A prévia é informativa; a contagem definitiva fica no detalhe. A captura é atômica: não existe público parcialmente preparado visível.
- Confirmação idempotente por UUID e hash de configuração. Público vazio é recusado. Seleção sem filtros exige confirmação adicional de toda a base.
- Configuração imutável depois de confirmar. Não há endpoint para editar campanhas.
- Uma campanha por workspace ocupa a posição. Ordem por confirmação e ID entre campanhas cujo horário mínimo já venceu. Agendamentos futuros não ocupam posição.
- A posição é mantida durante espera diária, bloqueio operacional ou pausa. Campanha pausada antes de adquirir a posição passa a bloquear quando chegar sua vez entre as elegíveis.
- Janela diária no mesmo dia, início inclusivo e fim exclusivo, no fuso IANA do workspace capturado na confirmação. Instantes persistidos em UTC. Todos os dias; sem recorrência ou janela atravessando meia-noite.
- Intervalo inteiro de 1 a 86.400 segundos; máximo não pode ser menor que mínimo. Após cada início, o intervalo é sorteado uma vez e persistido. Atraso do worker não provoca compensação por rajadas.
- Até 50 destinatários examinados por job, no máximo um início por transação. Ignorados não consomem intervalo.
- Pausar/retomar/cancelar/excluir não interrompem fluxos já iniciados. Retomada preserva o intervalo sorteado.
- Exclusão cancela os destinatários pendentes e arquiva a campanha. As linhas de auditoria não são apagadas. Um lead removido mantém sua referência numérica no relatório.
- Campanha termina quando não há destinatários pendentes; não aguarda o término dos fluxos individuais.
- O relatório distingue fluxo iniciado de mensagem entregue.

## Filtros compartilhados

`LeadFilter.vue` e `LeadFilterService` são usados na listagem de Leads e em Campanhas. O contrato JSON tem `version: 1`.

Os filtros existentes de pesquisa, combinação de etiquetas, ausência de etiquetas e período de cadastro mantêm sua semântica. Critérios adicionais têm combinador único E/OU, sem grupos aninhados:

| Campo | Operadores |
|---|---|
| Etiqueta | Possui / Não possui |
| Campo personalizado de texto | É igual a / Contém |
| Cadastro / última interação local | A partir de / Até |
| Atendimento humano / fluxo ativo | Possui / Não possui |

Os filtros adicionais são combinados por E com os filtros básicos. O catálogo só expõe campos personalizados de texto, tipo atualmente suportado pelo CRM. Não há consulta de histórico remoto para filtrar leads. A consulta sempre inclui workspace, com IDs do catálogo validados no servidor. Listagem, contagem, prévia, captura e revalidação usam o mesmo compilador de consultas.

O público inclui todos os contatos correspondentes aos filtros. Autorização, destino, pausas e execução ativa são verificados na admissão; portanto o total selecionado pode ser maior que o total iniciado. Motivos ficam visíveis por destinatário.

## Autorização e envio

A ficha do lead permite ao administrador registrar a autorização e sua origem/referência. Contatos existentes começam sem autorização. Ter telefone não autoriza comunicação. Desmarcar autorização registra descadastro. Alterações são auditadas com o usuário responsável.

A admissão requer autorização registrada, ausência de descadastro e destino individual válido. São respeitadas as pausas do motor e o atendimento humano. A opção de interromper fluxo ativo vem desligada; quando ligada, usa `FlowRuntime::finish` para encerrar a execução anterior e cancelar suas continuidades.

A autorização é revalidada no runtime e no transporte central, incluindo operações de envio em fila e fluxos iniciados pela campanha que avançaram por “Ir para Fluxo”. Revogar autorização impede novos envios; não desfaz mensagens já comprometidas com o provedor. O limitador global e a reconciliação de envio ambíguo são os existentes na integração UAZAPI. Campanhas não fazem chamadas de envio ao provedor.

## Persistência, concorrência e recuperação

- `campaigns`: configuração, versão publicada, posição, estado operacional e próximas datas.
- `campaign_leads`: IDs preservados, resultado, motivo, execução admitida e momento de processamento. Unicidade por campanha/lead.
- `flow_executions.campaign_lead_id`: chave única durável de origem para a primeira execução do destinatário. Saltos levam a origem no contexto, sem reutilizar a chave da execução inicial.
- Lock de linha do workspace serializa admissão e controles da campanha; lock de contato/contexto é o mesmo dos demais gatilhos do motor.
- A criação da execução, substituição da anterior e resultado do destinatário pertencem à mesma transação. Falha antes do commit desfaz tudo. Notificações de fila são emitidas após commit.
- O tick recupera execuções de campanha que ficaram sem notificação de início após commit. Ele reencaminha a mesma execução, sem admitir outra.
- Conexão indisponível bloqueia a campanha e mantém o público pendente. Verificação local a cada minuto, sem chamadas externas na admissão.
- Erro operacional desfaz a admissão, registra bloqueio e tenta novamente com backoff de 60/120/240 segundos. Após três erros, exige retomada administrativa. Nenhum destinatário é marcado em massa como falho por uma indisponibilidade sistêmica.
- A elegibilidade de agendamento e intervalo está no banco. Jobs duplicados e reinício de worker não redefinem o intervalo nem recriam destinatários.

## Operação

1. Executar a migração `2026_12_14_000001_create_campaigns.php`.
2. Manter Laravel Scheduler ativo (`schedule:work` no desenvolvimento ou a configuração de cron do Laravel no servidor) e workers/Horizon consumindo `automations` e as filas do executor existente.
3. O comando `php artisan campaigns:tick`, agendado a cada segundo, encaminha um job único por workspace elegível. Um tick isolado serve para diagnóstico; não é um daemon.
4. Homologar com número de teste autorizado: autorização/revogação, limites globais, reconciliação de envio ambíguo, conexão e mídia. Não foi feito envio real nesta implementação.
5. Após homologação operacional, definir `CAMPAIGNS_ENABLED=true` no ambiente e atualizar o cache de configuração conforme a implantação existente. Até lá, campanhas confirmadas ficam bloqueadas com motivo explícito, sem iniciar fluxos.

## Verificação automatizada

`tests/Feature/Chait/CampaignTest.php` cobre snapshot, idempotência, intervalos, horário, fila, pausas, cancelamento/exclusão, interrupção, isolamento, filtros e rollback de admissão. O teste de concorrência usa processos PHP independentes e schema PostgreSQL descartável para disputar admissão, pausa e cancelamento.

`tests/Browser/campaigns.spec.ts` cobre criação, prévia, confirmação e controles da campanha em desktop e celular, com schema de teste isolado e sem envio ao provedor.

As verificações locais não substituem a homologação UAZAPI real.

Resultado local final: 164 testes relacionados passaram (732 asserções), incluindo concorrência em PostgreSQL e integração com menus/pausas; 2 cenários Playwright passaram em 390 e 1440 px. Build, TypeScript, ESLint dos arquivos TypeScript alterados, Pint e formatação dos arquivos alterados passaram. A migração de Campanhas foi aplicada no ambiente local.

Na execução ampliada da suíte, 1.103 testes passaram e 2 falharam em `ContactTemplateTest` (resposta incerta da IA e rejeição de resposta da IA). As mesmas duas falhas foram reproduzidas numa cópia temporária com as alterações de integração de Campanhas revertidas, sem modificar a árvore de trabalho. Elas permanecem fora do escopo desta entrega.
