# Cadastro automático de clientes por webhook da agência

> Decisões consolidadas em 26/11/2026. Implementação local; piloto com uma plataforma e SMTP reais permanece pendente.

## Objetivo e decisões

Adicionar **Cadastros automáticos** ao painel da agência, sem depender da seleção de um workspace. Apenas seu administrador principal gerencia os links e os recebimentos. O cadastro manual e os webhooks de contatos dos workspaces continuam disponíveis.

| ID | Decisão confirmada |
| --- | --- |
| WH-01 | Cada solicitação autorizada cria um workspace e vincula o usuário como proprietário. |
| WH-02 | Contas novas recebem senha temporária por e-mail e precisam trocá-la no primeiro acesso. |
| WH-03 | Contas existentes na agência preservam seus dados e senha; outro workspace é adicionado. |
| WH-04 | Mapear um ID da operação, estável nos reenvios, para evitar duplicações no mesmo webhook. |
| WH-05 | Permitir uma condição opcional de liberação, como `status = aprovado`. |
| WH-06 | Nomear os ambientes como “Workspace de [nome da pessoa]”. |
| WH-07 | A senha temporária não expira por tempo; deixa de valer quando for trocada. |
| WH-08 | Aceitar JSON com um cadastro por chamada. |
| WH-09 | Compor o WhatsApp com texto fixo e campos recebidos, como `55{cliente.ddd}{cliente.numero}`. |
| WH-10 | Várias URLs secretas por agência, com configurações independentes, desativação e regeneração da chave. |
| WH-11 | Retentar e-mails automaticamente e permitir nova tentativa manual após esgotar as automáticas. |
| WH-12 | Numerar nomes repetidos dentro da conta: “Workspace de Maria”, “Workspace de Maria (2)” etc. |

Este fluxo automatizado complementa AG-11/AG-19 do plano de agências. O cadastro manual mantém a senha definida pelo administrador; a senha temporária obrigatória pertence ao novo cadastro automático.

## Configuração e exemplo

Área administrativa: `/agencia/cadastros-automaticos`. Cada link começa em **Teste**. A agência pode colar um exemplo ou abrir uma janela de captura de dez minutos, mapear os campos, simular e salvar como **Ativo**. **Desativado** recebe sem criar cadastros. Para substituir/apagar a amostra, é necessário retornar a Teste.

Exemplo de evento:

```json
{
  "purchase": { "id": "pedido-123", "status": "approved" },
  "customer": {
    "name": "Maria", "email": "maria@example.com",
    "ddd": "11", "phone": "999999999"
  }
}
```

| Destino | Configuração |
| --- | --- |
| Nome | `customer.name` |
| E-mail | `customer.email` |
| ID da operação | `purchase.id` |
| WhatsApp | Texto `55` + campo `customer.ddd` + campo `customer.phone` |
| Condição opcional | `purchase.status` igual ao texto `approved` |

O editor representa cada parte do WhatsApp como texto fixo ou campo selecionado, permitindo editar e reordenar. Não executa código ou expressões. O resultado é normalizado e validado como telefone internacional com DDI. Nome, e-mail e ID usam um campo de origem cada; a composição pertence somente ao WhatsApp.

A condição compara texto, número ou booleano com igualdade tipada; números inteiros e decimais equivalentes comparam como números. Campo ausente não atende à condição. Não há grupos de condições, lotes, scripts ou transformação arbitrária de outros campos.

Ativar exige os quatro mapeamentos, pelo menos um campo recebido na composição do WhatsApp e SMTP configurado na agência. A simulação funciona antes do SMTP para conferir os dados, sem conceder acessos ou enviar e-mails.

## Recebimento, isolamento e duplicações

Endpoint: `POST https://dominio-da-agencia/webhooks/agencia-cadastros/{chave}` com `Content-Type: application/json`.

- A chave e o domínio precisam corresponder à agência. O domínio central Chait não recebe esse cadastro por outra agência.
- A condição é avaliada antes dos campos obrigatórios. Um evento pendente pode não conter todos os dados do evento aprovado.
- Eventos em Teste, Desativado, ignorados ou inválidos não consomem o ID. A amostra não é retroprocessada ao ativar.
- Operações concluídas são únicas por webhook e ID. Repetir o ID retorna o resultado anterior, sem criar outro ambiente ou enviar outro e-mail. Se o e-mail for diferente, retorna conflito.
- Regenerar a chave invalida a URL antiga e preserva a mesma identidade de webhook e seu registro de operações. Outro webhook tem sua própria identificação de operações.
- A conta é localizada somente naquela agência, com e-mail normalizado. Outra agência ou o Chait direto pode ter o mesmo e-mail sem compartilhar a conta.
- Usuários bloqueados não são reativados nem recebem outro ambiente automaticamente.
- As operações são transacionais. Chamadas simultâneas para o mesmo ID criam um único workspace. IDs diferentes para o mesmo e-mail compartilham uma conta; o bloqueio do usuário serializa a numeração dos nomes.
- O workspace usa o nome registrado da conta. Para contas novas, é o nome recebido. O ambiente selecionado de uma conta existente é preservado.

As permissões são as atuais: proprietário para o cliente e vínculo administrativo para o principal da agência. Agência, papel e permissões nunca são aceitos do JSON recebido.

| HTTP | Resultado |
| --- | --- |
| 201 | Workspace criado, envio de acesso registrado. |
| 200 | Operação repetida, ignorada ou recebida em Teste. |
| 400 / 415 / 422 | JSON inválido, Content-Type incompatível ou dados/configuração inválidos. |
| 404 | Chave inválida, substituída ou em domínio de outra agência. |
| 409 | ID concluído para outro e-mail ou conta indisponível. |
| 429 | Limite de chamadas excedido. |
| 500 | Falha de infraestrutura; a origem pode tentar novamente com o mesmo ID. |

As respostas têm `data.status` ou `error.code` e não incluem senhas. Uma criação retorna referências da operação/workspace e situação inicial do envio. O limite por URL reaproveita `EXTERNAL_WEBHOOK_REQUESTS_PER_MINUTE` (120 por minuto por padrão); tamanho, profundidade e quantidade de campos seguem os limites JSON existentes.

## Senha temporária e e-mail

Contas novas recebem uma senha aleatória de 20 caracteres, armazenada como hash no usuário. O e-mail inclui usuário, senha temporária, workspace e endereço de login com a marca da agência. Contas existentes recebem apenas o aviso do novo ambiente e usam a senha atual.

O primeiro login direciona para `/primeiro-acesso/senha`. Páginas de operação, APIs e autenticação do tempo real ficam bloqueadas até a troca. A senha definitiva deve atender à política atual e ser diferente da temporária. A troca renova a sessão atual e invalida as sessões temporárias anteriores e o acesso persistido anterior. Recuperação de senha também conclui a etapa. Usuários existentes na migração não são marcados para troca.

O cadastro e a entrega pendente são confirmados na mesma transação. O envio usa uma outbox durável e jobs com referências, depois da confirmação. Falha da fila não perde a intenção; o scheduler reencaminha pendências. Não há chamadas SMTP dentro da transação de criação.

- Até cinco tentativas, com intervalos de 1 minuto, 5 minutos, 30 minutos e 2 horas.
- Após esgotar, o painel oferece **Tentar enviar novamente**, iniciando outro ciclo para a mesma entrega.
- Retentativas preservam a senha e os cadastros. Não recriam usuário ou workspace.
- A credencial necessária ao primeiro envio fica criptografada na outbox e não é serializada para a interface. É apagada após sucesso ou substituição da senha. Um job atrasado não envia a credencial já substituída.
- Falhas de SMTP mantêm a operação concluída e aparecem como envio pendente/com falha. Não há fallback para o SMTP Chait.
- Timeout de transporte pode gerar reenvio do mesmo e-mail; não se promete entrega exatamente uma vez pelo provedor. Isso não duplica o cadastro nem altera sua senha.

## Dados e histórico

As tabelas próprias separam configuração, operações concluídas, entregas e recebimentos. Chaves e exemplos ficam criptografados; segredos são ocultos nas serializações. O exemplo é mantido até ser substituído ou apagado pelo administrador.

O histórico de recebimentos é removido após 30 dias. O registro das operações concluídas permanece, preservando a proteção contra reenvios antigos. Os logs da aplicação não recebem o corpo do JSON, senhas, chaves, respostas SMTP ou bindings SQL. No servidor, evitar registrar URLs completas com chave nos logs de acesso dessa rota.

## Entregas e validação

| Etapa | Entrega | Estado |
| --- | --- | --- |
| 1 | URLs, captura, mapeamento, composição, condição e simulação | Implementado localmente. |
| 2 | Cadastro transacional, idempotência e numeração | Implementado localmente. |
| 3 | Primeiro acesso e proteção das sessões | Implementado localmente. |
| 4 | Outbox, retentativas, histórico e recuperação por scheduler | Implementado localmente. |
| 5 | Testes e documentação | Concluídos localmente; resultados abaixo. |
| 6 | Piloto com plataforma de origem e SMTP reais | Pendente. |

Testes específicos em `tests/Feature/Chait/AgencyRegistrationTest.php`: formatos, mapeamento, simulação, isolamento, reenvios, conflitos, contas bloqueadas, numeração, limpeza de histórico, primeiro acesso, recuperação de senha, outbox e SMTP simulado. A concorrência usa dois processos PHP e um schema PostgreSQL exclusivo de testes para verificar criação simultânea entre webhooks e repetição do mesmo ID.

O navegador verifica a configuração completa, composição do número, simulação, chamadas reais ao endpoint no servidor de teste e primeiro acesso em desktop/mobile. Serviços de e-mail são simulados; nenhum teste envia mensagens reais.

Validação concluída em 26/11/2026:

| Verificação | Resultado |
| --- | --- |
| Backend completo: `php -d memory_limit=1024M vendor/bin/pest --compact` | 890 testes aprovados; 4.957 asserções. |
| Cadastro automático: `tests/Feature/Chait/AgencyRegistrationTest.php` | 18 testes, incluindo concorrência real em PostgreSQL. |
| Playwright: agências, cadastro automático, administração de usuários, entrada, marca e suporte | 18 testes aprovados; desktop/mobile e claro/escuro. |
| `npm run test:voice` | 35 testes de frontend aprovados. |
| `npm run types:check` e `npm run build` | Aprovados. |
| Pint, Prettier e ESLint nos arquivos correspondentes alterados nesta entrega | Aprovados. |
| `npm run lint:check` global | Permanecem 65 erros de estilo em arquivos fora desta entrega. |

A migração foi aplicada ao banco **local** `chait` com backup privado anterior em `storage/app/private/backups/chait-before-registration-20261126-073858.dump` (permissão 0600, ignorado pelo Git). Foram preservados 1 usuário, 2 workspaces, 2 vínculos e 1 conexão UAZAPI. As quatro tabelas novas ficaram vazias, e nenhum usuário existente foi marcado para troca de senha. O sinal de reinício das filas foi emitido, e `https://chait.test/login` respondeu HTTP 200. Nenhuma agência real, cadastro automático real ou envio SMTP real foi criado nessa validação.

A implementação local está concluída. Publicação no servidor e piloto com a plataforma de origem/SMTP reais permanecem pendentes; seguir o procedimento abaixo no ambiente de destino.

## Operação e implantação

1. Fazer backup e aplicar a migração `2026_11_25_000002_create_agency_registration_webhooks` junto do código e frontend compatíveis.
2. Manter workers na fila `default` e scheduler ativo. Reiniciar os workers após publicar.
3. Confirmar o SMTP da agência em Configurações antes de ativar os webhooks.
4. Configurar a plataforma de origem com a URL e um ID estável da operação. Enviar primeiro um exemplo em Teste, conferir os mapeamentos e simular.
5. Ativar e validar um cadastro controlado, o e-mail, a troca de senha e o reenvio do mesmo ID. Conferir o histórico e o workspace criado.

Comandos de manutenção:

```sh
php artisan agency-registrations:recover-emails
php artisan agency-registrations:prune-receipts
```

O primeiro é agendado a cada minuto; o segundo, diariamente. Não reverter para uma versão sem a proteção de primeiro acesso depois de criar contas temporárias. Recuperação deve usar código compatível ou restauração coordenada de backup.
