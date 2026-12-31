# Revisão das telas do chAIt

Em 31/12/2026, a revisão cobriu as 41 páginas Vue em `resources/js/pages`. Foram alteradas 35 delas. Os ajustes seguem o [sistema visual](CHAIT-Design-System-UX-v1.md) e os [padrões de formulários e ajuda](../interfaces/regras-design-layout.md). A revisão preservou rotas, validações do servidor, permissões, integrações e regras de execução.

## Decisões por tela

Os nomes abaixo são relativos a `resources/js/pages`, sem a extensão `.vue`.

| Página                               | Decisão                                                                                                                                |
| ------------------------------------ | -------------------------------------------------------------------------------------------------------------------------------------- |
| `auth/login`                         | Destacar recuperação e cadastro, separar links de suporte e documentos.                                                                |
| `auth/register`                      | Manter o aceite e os links em texto corrido. Associar cada erro ao campo correspondente.                                               |
| `auth/confirm-registration`          | Informar validade do código e diferenciar confirmação de reenvio.                                                                      |
| `auth/confirm-password`              | Indicar envio e associar o erro à senha.                                                                                               |
| `auth/forgot-password`               | Exibir confirmação de envio e erro junto ao e-mail.                                                                                    |
| `auth/reset-password`                | Distinguir senha e confirmação, manter o aviso de token inválido.                                                                      |
| `auth/two-factor-challenge`          | Separar as duas alternativas de código e mostrar erros de cada uma.                                                                    |
| `auth/verify-email`                  | Orientar a abertura do link e confirmar o reenvio.                                                                                     |
| `auth/temporary-password`            | Explicar a troca obrigatória e manter a ação de saída acessível.                                                                       |
| `auth/delete-account`                | Destacar o bloqueio de acesso, a análise manual e a validade do código.                                                                |
| `dashboard`                          | Aumentar a legibilidade de mensagens, horários e notas, sinalizar falhas e melhorar o foco dos anexos e da imagem ampliada.            |
| `leads/index`                        | Dar espaço às ações no tablet e adequar o estado vazio à permissão de cadastro.                                                        |
| `leads/show`                         | Destacar criação de campos e etiquetas, explicar o nome protegido e indicar alterações pendentes.                                      |
| `campaigns/index`                    | Separar público, horários e confirmação. Destacar disparos desativados e seleção da base completa.                                     |
| `campaigns/show`                     | Destacar bloqueio, contagens e exclusão. Explicar a diferença entre início de fluxo e entrega de mensagem.                             |
| `flows/index`                        | Identificar o alcance da busca, distinguir estados e devolver o foco ao fechar o menu com Esc.                                         |
| `flows/triggers`                     | Numerar regras, explicar a prioridade e adaptar expressões, seletores e ações à largura do painel.                                     |
| `flows/editor`                       | Usar Ativo e Inativo também na IA. Realçar alterações pendentes, erros e criação de campos e etiquetas. Traduzir execuções conhecidas. |
| `sequences/index`                    | Diferenciar estados e associar o erro ao nome da sequência.                                                                            |
| `sequences/editor`                   | Mostrar erros junto ao intervalo e à data. Explicar a busca e o início da contagem de cada etapa.                                      |
| `settings/profile`                   | Diferenciar a solicitação de exclusão do salvamento e explicitar o bloqueio de acesso.                                                 |
| `settings/workspace`                 | Identificar o ícone salvo e quando a troca será aplicada.                                                                              |
| `settings/team`                      | Agrupar permissões por assunto e indicar salvamento por membro.                                                                        |
| `settings/contact-data`              | Esclarecer o tipo de campo na criação.                                                                                                 |
| `settings/privacy`                   | Aproximar do controle a ressalva sobre números em mensagens e imagens.                                                                 |
| `settings/whatsapp`                  | Priorizar as instruções de conexão e melhorar a leitura dos detalhes sem expor números protegidos.                                     |
| `settings/openai`                    | Mostrar se há uma chave configurada e orientar sua substituição.                                                                       |
| `webhooks/index`                     | Distinguir Teste e Ativo, realçar o link e vincular o erro ao nome.                                                                    |
| `admin/users`                        | Destacar o link de exclusões e orientar a revisão de filtros sem resultados.                                                           |
| `admin/agencies`                     | Separar dados da agência e acesso do administrador.                                                                                    |
| `admin/deletion-requests`            | Remover a segunda barra de navegação, traduzir a origem e identificar contas sem workspace.                                            |
| `agency/clients`                     | Agrupar os dados necessários apenas para contas novas e preservar a orientação de entrega manual.                                      |
| `agency/settings`                    | Explicar por que o teste depende do salvamento das mudanças de SMTP.                                                                   |
| `agency/registration-webhooks`       | Sinalizar o estado, explicar como começar e identificar erros ao criar o webhook.                                                      |
| `agency/registration-webhook-editor` | Diferenciar situação salva e pendente, destacar SMTP e tornar legíveis a composição do telefone, a captura e o histórico.              |

### Seis páginas mantidas

| Página                | Motivo                                                                                |
| --------------------- | ------------------------------------------------------------------------------------- |
| `settings/appearance` | As opções já incluem descrição e retorno de salvamento.                               |
| `settings/security`   | Os controles de segurança já têm confirmação e tratamento de erros.                   |
| `webhooks/editor`     | A revisão anterior já contemplou busca, chips removíveis e criação de tags no editor. |
| `support`             | A página já identifica o contato de suporte de cada ambiente.                         |
| `legal`               | A hierarquia de leitura é adequada. O conteúdo jurídico foi preservado.               |
| `welcome`             | A página não está vinculada à rota pública atual.                                     |

O arquivo de inicialização e os dois e-mails Blade foram avaliados e mantidos. Os ajustes compartilhados incluem foco na navegação, estados com texto e cor, mensagens de formulário e identificação do workspace na exportação de conversas.

## Conferência e limites

- No [chat](../interfaces/chat.md), várias etiquetas aceitam correspondência com qualquer uma. O foco da imagem ampliada retorna à miniatura após Esc.
- Em [campanhas](../modulos/campanhas.md), a prévia continua informativa. A lista final é definida na confirmação. Em telas estreitas, cada linha apresenta os rótulos junto dos valores.
- Em [fluxos](../modulos/fluxos-salvamento-automatico.md) e [sequências](../modulos/sequencias.md), os textos respeitam as diferenças de salvamento, ativação e publicação. A revisão preservou o canvas e a execução dos gatilhos.
- No [cadastro automático de agências](../planejamento/agencias-cadastro-automatico.md), a simulação continua disponível antes de configurar o SMTP. A ativação exige a configuração.
- O [teste de revisão visual](../../tests/Browser/ux-review.spec.ts) verifica largura útil em 390, 768, 1024 e 1440 px nos dois temas, além de navegação única na administração, erros de cadastro, busca e foco no menu de fluxos. As regras de palavras-chave também são verificadas em 320 px.
- O build de produção, a verificação de tipos e o ESLint dos testes alterados passaram. A rodada final de regressão aprovou 19 de 19 cenários. Rodadas específicas também verificaram campanhas, o editor de fluxos, as sequências, a criação de leads, o chat e os webhooks. O editor de fluxos já apresentava diferenças em relação ao Prettier. A formatação geral desse arquivo foi preservada para limitar as mudanças.
- As verificações locais usam Chromium, PostgreSQL de testes e serviços simulados. A inspeção das 41 páginas inclui revisão de código. A cobertura de navegador varia por tela. Teclado virtual em aparelho físico, leitores de tela e entregas por provedores reais não foram validados.
