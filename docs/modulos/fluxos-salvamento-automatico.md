# Fluxos: salvar alterações e ativar

O usuário vê apenas os estados **Ativo** e **Inativo** e o botão **Salvar**. Um fluxo novo começa inativo. Tanto fluxos ativos quanto inativos permitem editar blocos, mensagens, conexões e posições, inclusive pelo Assistente IA. Abrir ou editar um fluxo não interrompe seu funcionamento.

As alterações do editor são sincronizadas internamente após uma pausa de 500 ms, mas só passam a compor o conteúdo salvo quando o usuário clica em **Salvar**. O indicador continua mostrando alterações pendentes até essa confirmação. A sessão interna não é uma versão de execução, não exige gerenciamento manual e permite recuperar trabalho após uma interrupção. A navegação dentro da aplicação pede confirmação para descartar alterações; fechar ou recarregar a página também apresenta a confirmação do navegador, preservando a recuperação da sessão.

Ao salvar um fluxo ativo, o servidor valida estrutura, conteúdo, mídias e referências e disponibiliza a atualização atomicamente. Uma falha mantém a versão anterior funcionando e as alterações no editor para correção. Novos contatos usam a atualização; execuções em andamento continuam vinculadas à versão imutável com que começaram, mesmo que um bloco tenha sido removido no editor. Isso também significa que correções de preços ou mensagens não alcançam contatos que já estavam executando o fluxo.

Posições no canvas, enquadramento e a ordem de armazenamento dos nós e conexões não geram versões de execução. O servidor mantém esses ajustes no conteúdo editável. Salvar o mesmo comportamento novamente ou renomear o fluxo também não cria uma nova versão de execução. Versões e mídias necessárias a execuções em andamento são preservadas.

Fluxos inativos podem salvar configurações incompletas com estrutura válida. **Ativar** exige a validação completa. Uma gravação pendente termina antes da ativação. O Assistente IA mantém seu planejamento e aprovação, mas só altera a sessão do editor: o usuário salva e ativa.

Uma aba por vez assume a edição, independentemente de o fluxo estar ativo. O bloqueio é renovado a cada 20 segundos e expira após 60 segundos; outras abas exibem quem está editando. Revisões do fluxo e da sessão impedem sobrescritas por clientes desatualizados. O botão **Auto-organizar** reorganiza posições sem alterar conteúdo ou conexões e segue os mesmos bloqueios.

Inativar intencionalmente mantém o comportamento existente: impede novas entradas e encerra execuções, esperas, menus e sessões de IA. Respostas externas ou mensagens já encaminhadas podem terminar; trabalhos posteriores verificam o estado antes de continuar. Reativar não retoma execuções encerradas. Essa política é separada da edição de fluxos ativos.

Os seletores oferecem fluxos ativos. Destinos de “Ir para outro fluxo” precisam estar ativos na ativação e no salvamento de um fluxo ativo. Se o destino for inativado depois, a execução é encerrada ao chegar ao salto. Gatilhos e webhooks não iniciam fluxos inativos.

Sequências preservam suas programações. Ao chegar à etapa, consultam o fluxo naquele momento: se estiver inativo, pulam a etapa e iniciam a próxima espera, ou encerram a participação. Se a execução da etapa for interrompida pela inativação, a sequência segue para a próxima espera.

A importação continua sendo uma substituição confirmada do conteúdo de um fluxo inativo; a exportação fornece o conteúdo salvo. Os registros internos de execução continuam disponíveis para histórico, sem opção de escolher uma versão para executar.

A mudança reutiliza as tabelas existentes de versões e sessões, sem migração de banco. A migração histórica de simplificação continua descrevendo apenas a transição anterior.
