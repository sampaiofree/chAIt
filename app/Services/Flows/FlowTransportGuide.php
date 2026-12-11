<?php

namespace App\Services\Flows;

class FlowTransportGuide
{
    public function examples(): array
    {
        $node = fn ($id, $type, $data) => ['id' => $id, 'type' => $type, 'data' => $data];
        $edge = fn ($from, $output, $to) => ['source' => $from, 'output' => $output, 'target' => $to];
        $envelope = fn ($name, $nodes, $edges, $tags = [], $fields = []) => ['format' => 'chait-flow', 'schema_version' => '1.0', 'name' => $name, 'dependencies' => ['tags' => $tags, 'fields' => $fields], 'nodes' => $nodes, 'edges' => $edges];

        return [
            $envelope('Boas-vindas e coleta de nome', [
                $node('inicio', 'start', ['label' => 'Início']),
                $node('pergunta', 'content', ['label' => 'Perguntar nome', 'items' => [['id' => 'texto_nome', 'kind' => 'text', 'text' => 'Olá! Qual é seu nome?']]]),
                $node('coleta', 'wait_reply', ['label' => 'Guardar nome', 'field_ref' => 'nome', 'timeout_seconds' => 3600]),
                $node('sucesso', 'operations', ['label' => 'Identificar contato', 'actions' => [['id' => 'marcar', 'kind' => 'add_tag', 'tag_ref' => 'identificado']]]),
                $node('prazo', 'content', ['label' => 'Prazo encerrado', 'items' => [['id' => 'texto_prazo', 'kind' => 'text', 'text' => 'Quando precisar, envie uma nova mensagem.']]]),
            ], [$edge('inicio', 'next', 'pergunta'), $edge('pergunta', 'next', 'coleta'), $edge('coleta', 'replied', 'sucesso'), $edge('coleta', 'not_replied', 'prazo')], [['id' => 'identificado', 'name' => 'Contato identificado']], [['id' => 'nome', 'name' => 'Nome informado', 'type' => 'text']]),
            $envelope('Menu de atendimento', [
                $node('inicio', 'start', ['label' => 'Início']),
                $node('menu', 'menu', ['label' => 'Escolher assunto', ...FlowMenu::defaults(), 'question' => 'Como podemos ajudar?', 'options' => [['id' => 'vendas', 'label' => 'Vendas'], ['id' => 'suporte', 'label' => 'Suporte']]]),
                $node('vendas', 'content', ['label' => 'Catálogo pendente', 'items' => [['id' => 'catalogo', 'kind' => 'media', 'media_type' => 'document', 'original_name' => 'Catálogo de produtos.pdf', 'caption' => 'Conheça nossos produtos.']]]),
                $node('suporte', 'operations', ['label' => 'Abrir atendimento', 'actions' => [['id' => 'humano', 'kind' => 'open_human']]]),
            ], [$edge('inicio', 'next', 'menu'), $edge('menu', 'option:vendas', 'vendas'), $edge('menu', 'option:suporte', 'suporte')]),
            $envelope('Mensagem com campos do contato', [
                $node('inicio', 'start', ['label' => 'Início']),
                $node('mensagem', 'content', ['label' => 'Confirmar interesse', 'items' => [['id' => 'texto_interesse', 'kind' => 'text', 'text' => ['template_version' => 1, 'parts' => [
                    ['type' => 'text', 'text' => 'Olá '],
                    ['type' => 'standard', 'key' => 'primeiro_nome'],
                    ['type' => 'text', 'text' => '! Seu interesse registrado é: '],
                    ['type' => 'custom', 'field_ref' => 'interesse'],
                    ['type' => 'text', 'text' => '.'],
                ]]]]]),
            ], [$edge('inicio', 'next', 'mensagem')], [], [['id' => 'interesse', 'name' => 'Interesse', 'type' => 'text']]),
        ];
    }

    public function markdown(): string
    {
        $text = <<<'MD'
# Guia CHAIT para criar fluxos com uma IA

Anexe este guia à IA de sua preferência e descreva objetivo, mensagens, dados a coletar e o que fazer em cada caminho. Peça apenas um JSON compatível com este guia. Copie o resultado ou salve-o como `.json` e use **Importar JSON** no editor do fluxo que deseja substituir.

O fluxo precisa estar inativo para importar. A edição de blocos também está disponível enquanto ativo. Em **Ações do fluxo → Importar JSON**, use **Validar JSON** e depois **Confirmar importação**. A confirmação substitui os blocos, configurações e conexões do fluxo aberto e salva automaticamente, sem desfazer. O nome do fluxo permanece e o plano anterior do assistente é invalidado. Aguarde ou interrompa uma construção da IA antes de importar.

Revise mensagens, caminhos e pendências antes de usar **Ativar**. Somente o usuário ativa o fluxo; importar ou salvar não inicia automações. Enquanto ativo, o editor permite alterações. Clique em **Salvar** para aplicá-las às novas entradas; contatos em andamento continuam no conteúdo anterior. **Inativar** encerra as execuções em andamento, que não serão retomadas ao reativar. **Exportar JSON** baixa o conteúdo salvo do fluxo; revise mensagens e instruções internas antes de compartilhar o arquivo.

## Regras para gerar o arquivo

- Use `format: "chait-flow"` e `schema_version: "1.0"`. Um arquivo representa um fluxo completo com exatamente um bloco `start`.
- Use identificadores locais de texto únicos para blocos; itens, ações e opções também precisam de IDs locais. Não invente IDs de banco, credenciais ou URLs de arquivos.
- Declare etiquetas em `dependencies.tags` com `id`, `name` e `color` opcional. Declare campos em `dependencies.fields` com `id`, `name` e `type: "text"`.
- Use `tag_ref` e `field_ref` para apontar às dependências declaradas. O CHAIT reutiliza recursos de mesmo nome ou cria os ausentes após a confirmação. Nomes conflitantes precisam ser corrigidos.
- Campos padrão de Condição usam `field_key`: `display_name`, `email` ou `cpf`, sem dependência personalizada.
- Cada conexão contém `source`, `output` e `target`. Use somente as saídas documentadas abaixo. Uma saída aceita no máximo uma conexão; caminhos podem convergir. Ciclos e retornos são proibidos.
- Uma saída sem conexão encerra o ramo. Não crie um bloco de encerramento inexistente. Blocos desconectados do início não executam.
- Texto com pergunta não aguarda nem coleta resposta: adicione `wait_reply` para coletar ou use `menu` para escolhas.
- Arquivos são pendências: informe `media_type`, descrição em `original_name` e legenda opcional. O usuário anexa o arquivo depois; nenhum arquivo é transportado.
- Atendentes, outros fluxos e sequências precisam ser selecionados manualmente no editor. Preserve a operação, omitindo o destino.
- Abrir atendimento humano ou pausar automações encerra a execução e deve ser a última ação do bloco.
- Botão no Conteúdo não cria ramificações nem espera clique. Use Menu para escolhas com caminhos diferentes.
- Preserve os IDs locais dos itens, ações e opções ao editar. No Menu, cada opção usa `option:{id}`; renomear ou reordenar não muda esse ID. Ao excluir uma opção, remova também sua conexão. `continue` trata prazo vencido ou limite de respostas inválidas, não uma escolha válida.
- Aguardar Resposta agrupa textos antes de gravar no campo. `reply_grouping_seconds` é opcional, aceita inteiros de 1 a 90 e tem padrão 5. O lote fecha após essa pausa sem novos textos ou ao atingir três vezes o intervalo desde o primeiro texto. O prazo de resposta continua sendo `timeout_seconds`.
- Limite: 5 MiB, 200 blocos e 500 conexões. Campos e listas têm os limites descritos no contrato abaixo.
- Configurações podem ficar pendentes, mas não invente propriedades, blocos ou ligações. Se a importação falhar, cole os erros copiados na IA e peça uma correção.
- Ao aperfeiçoar um arquivo exportado com um bloco IA já existente, preserve esse bloco, suas instruções, identificador e ligações. O importador o reconhece; este guia documenta somente a criação dos demais blocos e não ensina a criar ou configurar blocos IA.
- Ao reimportar um bloco IA, textos, instruções, saídas, limites numéricos, contexto inicial e preferência de carregar histórico são preservados. Modelo e ações de expiração/limite voltam aos padrões atuais; a permissão de sobrescrever campos é desativada. Etiquetas/campos são associados às dependências e mídias precisam ser anexadas novamente. Revise essas configurações antes de ativar.

## Campos do contato nas mensagens

Textos e legendas de Conteúdo, além da mensagem, rótulo e destino dos botões URL/Copiar, aceitam texto simples ou um documento `template_version: 1` com `parts`. Cada parte é um texto (`type: "text"`, `text`), um campo padrão (`type: "standard"`, `key`) ou um campo personalizado (`type: "custom"`, `field_ref`). Os campos padrão são `nome`, `primeiro_nome` e `telefone`. No arquivo portátil, o `field_ref` precisa apontar para um campo declarado em `dependencies.fields`; não use IDs de banco.

Somente o documento estruturado insere campos: escrever `{nome}` como texto comum permanece literal no CHAIT. Campos sem valor são substituídos por texto vazio, sem alternativa automática. Declarar um campo nas dependências não preenche o cadastro do contato. O exemplo de mensagem personalizada abaixo pressupõe um interesse já registrado.

Menu, todo o Botão Resposta (inclusive mensagem e rótulo), Operações, Condição, nomes e descrições não aceitam chips. Remova os chips antes de trocar um botão para Resposta. Preserve o documento completo ao editar e respeite os limites também depois de substituir os campos; URLs precisam continuar válidas com HTTP/HTTPS.

## Blocos disponíveis para criação

MD;
        foreach (app(FlowCapabilities::class)->catalog()['nodes'] as $node) {
            if ($node['type'] === 'ai') {
                continue;
            }
            $usage = $node['type'] === 'start' ? 'Inclua exatamente um início, sem conexões de entrada.' : $node['usage'];
            $outputs = array_column($node['outputs'], 'id');
            if ($node['type'] === 'menu') {
                $outputs[] = 'option:{id da opção}';
            }
            $text .= "- **{$node['label']}** (`{$node['type']}`): {$usage} Saídas: ".($outputs ? implode(', ', $outputs) : 'nenhuma').".\n";
            foreach ($node['outputs'] as $output) {
                $text .= "  - `{$output['id']}`: {$output['meaning']}\n";
            }
        }
        $text .= "\n## Exemplos completos\n\n";
        foreach ($this->examples() as $example) {
            $text .= '### '.$example['name']."\n\n```json\n".json_encode($example, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n```\n\n";
        }
        $schema = app(FlowTransportContract::class)->schema(false);
        foreach ($schema['properties']['nodes']['items']['oneOf'] as &$variant) {
            unset($variant['properties']['position']);
        }
        unset($variant);
        $text .= "## Contrato dos campos e limites\n\nEste JSON Schema documenta os blocos autorizados neste guia. A aplicação também verifica as conexões e os recursos declarados.\n\n```json\n".json_encode($schema, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n```\n";

        return $text;
    }
}
