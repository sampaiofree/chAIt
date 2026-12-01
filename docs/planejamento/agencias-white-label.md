# Chait para agências — briefing e implementação

> Data das decisões: 25/11/2026. Implementação local; implantação e homologação com uma agência real permanecem pendentes. Este documento é a referência para evolução gradual do módulo.

## Objetivo

Atender clientes diretos e agências na mesma aplicação, com domínio, marca, usuários e carteira próprios para cada agência. O workspace continua sendo a unidade de atendimento: um número de WhatsApp, equipe, contatos, fluxos e integrações separados.

## Decisões confirmadas

| ID | Decisão |
| --- | --- |
| AG-01 | Clientes diretos e agências coexistem na plataforma. |
| AG-02 | Funcionários dos clientes podem acessar o sistema para atender. |
| AG-03 | Domínio próprio desde a primeira versão; cadastro pelo administrador Chait e configuração manual de DNS e HTTPS. Sem assistente ou verificação automática de DNS. |
| AG-04 | Login e telas mostram somente a marca da agência. |
| AG-05 | A agência cadastra clientes e cria seus workspaces. |
| AG-06 | O administrador principal da agência tem acesso administrativo a todos os seus workspaces. |
| AG-07 | Apenas um administrador principal por agência. Equipe interna da agência fica para depois. |
| AG-08 | Cada cliente pode ter um administrador próprio para gerenciar seus atendentes. |
| AG-09 | Preservar a lógica atual: um número por workspace; uma conta pode participar de vários workspaces dentro do seu ambiente. |
| AG-10 | Contas independentes por agência. O mesmo e-mail pode ter registros e senhas diferentes no Chait direto e em cada agência. |
| AG-11 | Somente a agência cadastra novos clientes; sem cadastro público em seu domínio. |
| AG-12 | A própria agência configura e testa seu serviço de e-mail. |
| AG-13 | E-mail por SMTP, com credenciais e remetente próprios. |
| AG-14 | UAZAPI central do Chait. OpenAI continua configurada por workspace. |
| AG-15 | Cobrança manual, fora do sistema. |
| AG-16 | Sem limite de workspaces por agência nesta etapa. |
| AG-17 | Suspensão de agências fica para depois. |
| AG-18 | Nome, logo e favicon configuráveis; cores e layout atuais preservados. |
| AG-19 | Manter cadastro com senha definida pelo administrador; entrega do acesso combinada diretamente com o usuário. |
| AG-20 | Links externos da agência para termos e privacidade; suporte com sua marca e contato. |
| AG-21 | Transferências entre Chait e agências ficam para depois. |

## Arquitetura implementada

### Ambientes e autenticação

- `tenants` representa o ambiente direto (`platform`) ou uma agência (`agency`). Uma agência possui um domínio e um administrador principal. Não há entidade adicional de empresa ou filiais.
- Usuários e workspaces possuem `tenant_id` obrigatório. O índice de e-mail usa ambiente e e-mail normalizado; não existe identidade compartilhada entre agências.
- A migração atribui todos os usuários, workspaces e tokens existentes ao Chait direto, preservando seus IDs e vínculos. Detecta conflitos de e-mail antes de alterar os dados; não mescla contas.
- O domínio seleciona o ambiente no servidor antes da autenticação, do compartilhamento Inertia e dos bindings de rotas. Domínios desconhecidos retornam 404.
- O provedor de autenticação restringe consultas por credenciais, sessão e acesso persistido ao ambiente atual. Desafios 2FA pendentes também são verificados nesse ambiente.
- Os tokens de recuperação são separados por ambiente/e-mail. Alterações de perfil, senha, 2FA e bloqueio por pedido de exclusão afetam somente aquele registro de usuário.
- A exclusão da conta do administrador principal é encaminhada ao suporte, assim como a conta administrativa Chait, para não deixar a agência sem responsável. A exclusão comum de conta não funciona como suspensão da agência.
- Cookies de sessão são restritos ao host. Um usuário de agência com o mesmo e-mail do administrador Chait não recebe privilégios da plataforma.
- Consultas HTTP de usuários e workspaces são limitadas ao ambiente. Jobs não herdam contexto de navegador: usam os identificadores persistidos e as verificações existentes de workspace e permissões.

### Administração e operação

| Endereço | Acesso e função |
| --- | --- |
| `/admin/agencias` | Administrador Chait: listar, criar e editar agências, domínio e dados do administrador principal. |
| `/agencia/clientes` | Administrador da agência: carteira, criação de clientes e entrada nos workspaces. |
| `/agencia/configuracoes` | Administrador da agência: marca, suporte, documentos externos e SMTP. |

Criar uma agência não gera workspace pessoal para seu administrador. Seu login leva à carteira, inclusive vazia. A agência cria o workspace do cliente e uma conta administrativa, ou vincula uma conta já existente naquele ambiente, preservando os dados e a senha desta.

O administrador principal recebe um vínculo `admin` em cada novo workspace; o administrador do cliente recebe o papel `owner`. Os demais atendentes usam o cadastro e as permissões existentes. O banco continua guardando o usuário real que executa cada operação; não há impersonação.

As rotas de atendimento, leads, fluxos, configurações e troca de workspace permanecem as atuais. A seleção de workspace e os vínculos de equipe exigem correspondência do ambiente. A administração de usuários diretos não passa a pesquisar contas de outras agências.

### Marca e páginas públicas

A identidade é aplicada no login, navegação, nome da aplicação, carregamento inicial, favicon, suporte e mensagens de e-mail. Enquanto não houver logo, aparece o nome da agência. A imagem fornecida é preservada nos temas claro e escuro; os efeitos específicos da logo Chait não são aplicados a ela.

Logo aceita PNG/JPG/WebP até 2 MB; favicon aceita PNG até 512 KB. É possível substituir ou remover os arquivos. Nome e ícone do workspace continuam identificando o cliente atendido.

Termos e privacidade são URLs HTTPS externas, configuradas pela agência. Os links ficam ocultos enquanto ausentes, e os endereços internos correspondentes só redirecionam quando há configuração. O suporte mostra o e-mail da agência ou orienta o usuário a procurar seu administrador.

### E-mail e integrações

- SMTP configurado com servidor, porta, STARTTLS/TLS implícito, usuário, senha e remetente. Configurações são criptografadas no banco; a senha não é devolvida à interface. Campo de senha vazio preserva o segredo salvo.
- O teste usa a configuração salva e envia ao endereço do administrador autenticado. O transporte é criado por envio e encerrado depois, sem reconfigurar o mailer global de outros ambientes.
- O transporte exige TLS e verifica o certificado. Resolução do servidor SMTP rejeita endereços privados/reservados; o IP validado é usado na conexão para evitar troca de destino entre validação e conexão.
- Falhas são registradas com identificação do ambiente, sem credenciais ou conteúdo. Não existe fallback silencioso para o SMTP Chait. A recuperação pública mantém uma resposta genérica para contas existentes ou inexistentes.
- E-mails de agência usam texto, marca e links daquele ambiente. O Chait direto conserva seu serviço atual.
- Recuperação de senha e verificação de e-mail da agência usam notificações em fila com payload criptografado; manter os workers ativos. O envio de teste SMTP continua síncrono para apresentar o resultado ao administrador.
- A UAZAPI mantém a configuração central. Novos callbacks usam o endereço canônico `APP_URL`; o segredo e a conexão determinam o workspace. Webhooks de agência não podem ser usados no domínio de outra agência.
- As chaves OpenAI e os demais recursos de atendimento permanecem por workspace.

## Etapas e andamento

| Etapa | Entrega | Estado |
| --- | --- | --- |
| 0 | Briefing, decisões, referências e checklist | Documentado neste arquivo. |
| 1 | Ambientes, migração e isolamento de autenticação/dados | Implementado localmente; evidências de validação abaixo. |
| 2 | Administração Chait e carteira vazia funcional | Implementado localmente. |
| 3 | Marca, suporte, documentos e SMTP | Implementado localmente. |
| 4 | Cadastro de clientes e operação dos workspaces | Implementado localmente. |
| 5 | Homologação e piloto real | Pendente de infraestrutura e credenciais reais. |

Cada evolução deverá atualizar este documento, registrar evidências e manter separados os recursos implementados, os homologados e os adiados.

## Validação

Os cenários automatizados estão em `tests/Feature/Chait/AgencyTest.php` e `tests/Browser/agencies.spec.ts`, com regressões nas suítes existentes. Cobertura prevista:

- Cadastro/edição de agência, exclusividade de domínio e administrador sem workspace pessoal.
- Mesmo e-mail com credenciais independentes; recuperação de senha separada e tentativa de reutilizar token em outro ambiente.
- Recusa de domínio desconhecido, cadastro público, sessão/2FA estrangeiros e URLs de workspace de outra agência.
- Carteira vazia, criação de cliente, vínculo de conta existente e acesso dos administradores corretos.
- SMTP criptografado e ausente nas respostas públicas; senha preservada ao editar sem preencher o segredo; falhas sem fallback.
- Marca e links corretos em desktop/mobile, claro/escuro; ausência de erros de JavaScript.
- Preservação da autenticação, cadastro, atendimento e automações dos clientes diretos.

Resultados locais em 25/11/2026:

| Verificação | Resultado |
| --- | --- |
| Backend completo: `php -d memory_limit=1024M vendor/bin/pest --compact` | 872 testes aprovados; 4.789 asserções. |
| Playwright: agências, administração de usuários, entrada, marca e suporte | 16 testes aprovados; desktop/mobile e claro/escuro. |
| `npm run test:voice` | 35 testes de frontend aprovados. |
| `npm run types:check` e `npm run build` | Aprovados. |
| Pint, Prettier e ESLint dos arquivos desta entrega; `git diff --check` | Aprovados. |
| `npm run lint:check` global | 65 erros de estilo em arquivos fora desta entrega; o lint global ainda não está aprovado. |

Os testes usam banco PostgreSQL de testes, schemas isolados no navegador e serviços simulados, sem envio real de WhatsApp ou e-mail. As capturas foram inspecionadas, incluindo contraste dos campos no tema escuro e layout mobile. O teste existente de administração fecha a notificação de sucesso antes de verificar os botões em diferentes larguras, evitando que a notificação sob o ponteiro pause seu próprio descarte e cubra o botão no tablet.

A migração também foi aplicada ao banco **local** `chait`, preservando as quantidades de usuários, workspaces, vínculos e conexões. O sinal de reinício das filas foi emitido, e o login local respondeu HTTP 200. Nenhuma agência real foi cadastrada nesse banco. Backup privado anterior à migração: `storage/app/private/backups/chait-before-agencies-20261125-200647.dump` (permissão 0600, ignorado pelo Git). Isso não representa implantação em produção ou homologação com provedores reais.

## Implantação e piloto

1. Fazer backup e verificar a migração em uma cópia do banco antes da produção. Implantar código, migração e frontend compatíveis; reiniciar workers para não misturar versões de autenticação.
2. Manter `APP_URL` no endereço canônico do Chait. Não apontá-lo ao domínio de uma agência. Publicar `storage` conforme o procedimento existente.
3. Cadastrar a agência em `/admin/agencias`, incluindo domínio sem protocolo/caminho e credenciais iniciais do administrador. Configurar DNS, virtual host e certificado HTTPS manualmente.
4. Acrescentar o domínio à lista `REVERB_ALLOWED_ORIGINS`, preservando os anteriores. Atualizar o cache de configuração e reiniciar Reverb conforme o deploy existente. Não usar wildcard para substituir essa lista.
5. Acessar o domínio da agência, configurar marca, suporte, documentos e SMTP. Verificar o remetente no serviço contratado e executar o teste de envio.
6. Cadastrar um cliente de teste, conectar seu WhatsApp e configurar OpenAI quando necessário. Homologar login, recuperação, atendimento em tempo real, fluxos e equipe com dados de teste.
7. Registrar a evidência do piloto antes de liberar clientes reais. DNS, certificados e entrega com provedores reais não são comprovados pelos testes locais.

Após criar agências, não reverter para o código antigo de autenticação global. A migração recusa reversão nessa condição. Recuperação deve usar versão compatível ou restauração coordenada do backup, sem descartar silenciosamente os novos dados.

## Fora desta versão

O [cadastro automático por webhook](agencias-cadastro-automatico.md) é uma evolução posterior, com decisões WH-01 a WH-12 e proteção própria de primeiro acesso. Seu andamento e operação são registrados naquele documento.

Equipe interna da agência, suspensão, limites de workspaces, cobrança automática, transferência de clientes existentes, agrupamento de filiais/empresas, cores próprias, UAZAPI própria por agência e convites de primeiro acesso. Essas pendências não autorizam implementação sem novo planejamento.
