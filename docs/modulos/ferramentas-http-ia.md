# Ferramentas HTTP no bloco IA

As ferramentas ficam na aba **Saídas e recursos** do bloco IA. Cada bloco aceita até 20 ferramentas, com nome, instruções, método, endpoint HTTPS, até 10 headers protegidos e até 30 parâmetros obrigatórios. Não há biblioteca de integrações nem novo tipo de bloco.

Os parâmetros podem vir da IA (texto coletado na conversa), de um campo personalizado do contato ou de um valor fixo. Somente os parâmetros da IA aparecem nos argumentos do Function Calling. Os demais são resolvidos pelo Laravel, usando os campos atuais do contato no workspace. Campo vazio impede o envio; o modelo pode usar `preencher_campo` somente com a permissão já configurada no bloco.

GET envia query string. POST, PUT, PATCH e DELETE enviam JSON. O endpoint deve usar HTTPS na porta 443, sem credenciais, fragmentos ou query string fixa. Valores sensíveis devem ir em POST. Não inclua tokens em instruções, URLs ou parâmetros fixos: use os headers protegidos.

## Credenciais e versões

Os headers são criptografados em `ai_http_secrets`; o grafo contém apenas referências. Alterar um valor gera uma nova referência, preservando as versões em execução. Deixar a senha em branco preserva a referência atual. O editor não recebe o valor salvo e o backup de recuperação da aba não grava senhas. Alterar o nome do header exige reconfigurar o valor.

Exportações removem as referências privadas e os valores protegidos. Importações mantêm os nomes dos headers, mas precisam de reconfiguração manual antes da publicação. O assistente de construção de fluxos não recebe nem configura ferramentas HTTP; a configuração é manual no editor. Referências a campos nas ferramentas protegem os campos contra exclusão, inclusive em rascunhos.

## Execução e recuperação

A execução usa a versão vinculada à sessão e a mesma conversa da Responses API. A API recebe no máximo cinco requisições HTTP por interação, até dez segundos por requisição, dentro do orçamento global de vinte ferramentas e 150 segundos. Redirecionamentos e proxies são desabilitados, TLS é verificado e o endereço IP validado é fixado na conexão. Destinos privados, reservados, locais ou de metadados são bloqueados; ambientes de execução precisam de cURL.

A chamada é reservada em transação curta em `ai_session_actions`, com HTTP fora dos locks. O mesmo `call_id` recupera seu resultado. Operações mutáveis com a mesma ferramenta e parâmetros resolvidos não são reenviadas na mesma sessão. Uma chave `Idempotency-Key` estável é enviada para esses métodos; a API externa precisa implementar a idempotência de negócio, inclusive entre sessões.

Timeout ou falha de transporte retorna resultado incerto, sem retry. Uma reserva sem resultado recuperável também retorna estado incerto. Resultados temporários são criptografados por quinze minutos; o agendador elimina os conteúdos expirados a cada minuto. A sessão é revalidada antes do envio e antes da entrega do resultado.

Respostas têm limite de 16 KiB e são tratadas como dados não confiáveis. `success` com HTTP 2xx indica sucesso de transporte: o modelo deve conferir os dados de negócio antes de confirmar a operação. Respostas de erro e dados ausentes voltam à IA sem serem tratados como falha da OpenAI.

## Validação e entrega

Aplicar a migration `2026_12_14_140000_create_ai_http_tools.php` e manter o agendador Laravel ativo. Não há configuração adicional nem credenciais de integração embutidas no código.

Os testes automatizados cobrem matrícula com as três origens de parâmetros, consulta por GET, continuidade da conversa, credenciais imutáveis, importação/exportação, isolamento, campos vazios, SSRF, timeout, duplicidade e limite de resposta. O teste de navegador cobre configuração, salvamento mascarado, reabertura e remoção.

Antes da liberação em produção, homologar matrícula e certificado com uma API externa de teste, incluindo autorização do aluno, interpretação de falhas de negócio e comportamento real de idempotência. Os testes HTTP fake não substituem essa homologação.

### Observação sobre a suíte ampliada

A verificação de ContactTemplate encontrou duas falhas que também se reproduzem com os serviços originais de `HEAD`: `AI uncertain response persists only transport metadata and reconciliation never calls the model again` e `AI confirmed reply rejection continues and releases the remote conversation`. Ambas envolvem envio/reconciliação WhatsApp e permanecem fora desta alteração. Os arquivos dessa suíte dependem dos helpers de AiBlockTest e FlowContentButtonTest e precisam ser carregados juntos. Para rodadas maiores, usar `php -d memory_limit=512M vendor/bin/pest` evita o limite local de 128 MiB.
