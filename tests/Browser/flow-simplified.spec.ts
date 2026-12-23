import { test, expect } from '@playwright/test';
import type { Page } from '@playwright/test';
import type { FlowGraph } from '../../resources/js/composables/useFlowAssistant';

async function createFlow(page: Page, email = 'admin@example.test') {
    await page.goto('/login');
    await page.getByLabel('E-mail', { exact: true }).fill(email);
    await page.getByLabel('Senha', { exact: true }).fill('password');
    await page.getByRole('button', { name: 'Entrar', exact: true }).click();
    await expect(page).toHaveURL(/\/dashboard$/);
    const flowsUrl = await page
        .getByRole('link', { name: 'Fluxos', exact: true })
        .getAttribute('href');
    expect(flowsUrl).toMatch(/\/workspaces\/\d+\/flows$/);
    await page.goto(flowsUrl!);
    const csrf = await page
        .locator('meta[name="csrf-token"]')
        .getAttribute('content');
    const response = await page.request.post(flowsUrl!, {
        headers: { 'X-CSRF-TOKEN': csrf || '', Accept: 'application/json' },
        data: { name: 'Novo fluxo' },
    });
    expect(response.ok()).toBeTruthy();
    const flow = (await response.json()).data;
    const endpoint = `${flowsUrl}/${flow.id}`;
    await page.goto(endpoint);
    await expect(page.getByLabel('Nome do fluxo')).toBeEnabled();

    return endpoint;
}

test('automation opens from the editor without a WhatsApp connection', async ({
    page,
}) => {
    await createFlow(page, 'existing@example.test');
    await page.getByRole('link', { name: 'Automação', exact: true }).click();
    await expect(page).toHaveURL(/\/flow-triggers$/);
    await expect(
        page.getByRole('link', { name: 'Conectar WhatsApp' }),
    ).toHaveAttribute('href', '/settings/whatsapp');
    await expect(
        page.getByRole('button', { name: 'Salvar gatilhos' }),
    ).toHaveCount(0);
    await page.getByRole('link', { name: 'Sequências', exact: true }).click();
    await expect(page).toHaveURL(/\/sequences$/);
});

test('edits require Save and only one browser tab can edit', async ({
    page,
    context,
}) => {
    const endpoint = await createFlow(page);
    await page.getByLabel('Nome do fluxo').fill('Fluxo salvo automaticamente');
    await page.getByRole('button', { name: 'Salvar', exact: true }).click();
    await expect
        .poll(
            async () =>
                (await (await page.request.get(`${endpoint}/assistant`)).json())
                    .data.flow.name,
        )
        .toBe('Fluxo salvo automaticamente');
    await expect(page.getByText('Todas as alterações salvas')).toBeVisible();
    await expect(page.getByText('Fluxo salvo com sucesso.', { exact: true })).toBeVisible();
    const other = await context.newPage();
    await other.goto(endpoint);
    await expect(other.getByLabel('Nome do fluxo')).toBeDisabled();
    await expect(other.getByText(/está editando/)).toBeVisible();
    await page.close();
    await expect(other.getByLabel('Nome do fluxo')).toBeEnabled({
        timeout: 12000,
    });
    await other.getByLabel('Nome do fluxo').fill('Outra pessoa assumiu');
    await other.getByRole('button', { name: 'Salvar', exact: true }).click();
    await expect
        .poll(
            async () =>
                (
                    await (
                        await other.request.get(`${endpoint}/assistant`)
                    ).json()
                ).data.flow.name,
        )
        .toBe('Outra pessoa assumiu');
});

test('an incomplete flow cannot be activated', async ({ page }) => {
    await createFlow(page);
    await page.getByRole('button', { name: 'Ativar', exact: true }).click();
    await expect(page.getByText(/Conecte e configure/)).toBeVisible();
    await expect(page.getByText('Inativo', { exact: true })).toBeVisible();
});

test('an active flow remains editable and saving applies changes without inactivation', async ({
    page,
    context,
}) => {
    const endpoint = await createFlow(page);
    const document = {
        format: 'chait-flow',
        schema_version: '1.0',
        name: 'Importado',
        dependencies: { tags: [], fields: [] },
        nodes: [
            { id: 'start', type: 'start', data: { label: 'Início' } },
            {
                id: 'content',
                type: 'content',
                data: {
                    label: 'Mensagem',
                    items: [{ id: 'item', kind: 'text', text: 'Olá!' }],
                },
            },
        ],
        edges: [{ source: 'start', output: 'next', target: 'content' }],
    };
    await page.getByRole('button', { name: 'Ações do fluxo' }).click();
    await page.getByRole('menuitem', { name: 'Importar JSON' }).click();
    await page.getByLabel('Conteúdo JSON').fill(JSON.stringify(document));
    await page.getByRole('button', { name: 'Validar JSON' }).click();
    await page.getByRole('button', { name: 'Confirmar importação' }).click();
    await expect
        .poll(
            async () =>
                (await (await page.request.get(`${endpoint}/assistant`)).json())
                    .data.flow.graph.nodes.length,
        )
        .toBe(2);
    const other = await context.newPage();
    await other.goto(endpoint);
    await expect(other.getByLabel('Nome do fluxo')).toBeDisabled();
    await page.getByRole('button', { name: 'Ativar', exact: true }).click();
    await expect(page.getByText('Ativo', { exact: true })).toBeVisible();
    await expect(other.getByText('Ativo', { exact: true })).toBeVisible({
        timeout: 10000,
    });
    await expect(page.getByLabel('Nome do fluxo')).toBeEnabled();
    await expect(
        page.getByRole('button', { name: 'Auto-organizar', exact: true }),
    ).toBeEnabled();
    await expect(
        other.getByRole('button', { name: 'Auto-organizar', exact: true }),
    ).toBeDisabled();
    await expect(
        page.getByRole('button', { name: 'Assistente IA' }),
    ).toBeEnabled();
    const versionBefore = (await (await page.request.get(endpoint + '/assistant')).json()).data.flow.published_version_id;
    await page.getByLabel('Nome do fluxo').fill('Ativo editado');
    await expect(page.getByText('Alterações aguardando salvamento')).toBeVisible();
    expect((await (await page.request.get(endpoint + '/assistant')).json()).data.flow.name).not.toBe('Ativo editado');
    await page.getByRole('button', { name: 'Salvar', exact: true }).click();
    await expect(page.getByText('Todas as alterações salvas')).toBeVisible();
    const savedFlow = (await (await page.request.get(endpoint + '/assistant')).json()).data.flow;
    expect(savedFlow.name).toBe('Ativo editado');
    expect(savedFlow.is_active).toBe(true);
    expect(savedFlow.published_version_id).toBe(versionBefore);
    await page.getByRole('button', { name: 'Inativar', exact: true }).click();
    await page.getByRole('button', { name: 'Confirmar', exact: true }).click();
    await expect(page.getByLabel('Nome do fluxo')).toBeEnabled();
    await expect(
        page.getByRole('button', { name: 'Auto-organizar', exact: true }),
    ).toBeEnabled();
    await expect(other.getByText('Inativo', { exact: true })).toBeVisible({
        timeout: 10000,
    });
});

for (const width of [1440, 390]) {
    test(`auto-organize separates blocks and persists the layout at ${width}px`, async ({
        page,
        context,
    }) => {
        await page.setViewportSize({ width, height: 900 });
        const endpoint = await createFlow(page);
        const organize = page.getByRole('button', {
            name: 'Auto-organizar',
            exact: true,
        });
        await expect(organize).toBeDisabled();
        const document = {
            format: 'chait-flow',
            schema_version: '1.0',
            name: 'Blocos sobrepostos',
            dependencies: { tags: [], fields: [] },
            nodes: [
                { id: 'start', type: 'start', data: { label: 'Início' } },
                ...['Mensagem longa', 'Continuação', 'Bloco desconectado'].map(
                    (label, index) => ({
                        id: `content-${index}`,
                        type: 'content',
                        data: {
                            label,
                            items: [
                                {
                                    id: `item-${index}`,
                                    kind: 'text',
                                    text: 'Olá! '.repeat(index === 0 ? 30 : 1),
                                },
                            ],
                        },
                    }),
                ),
            ].map((node) => ({ ...node, position: { x: 80, y: 80 } })),
            edges: [
                { source: 'start', output: 'next', target: 'content-0' },
                { source: 'content-0', output: 'next', target: 'content-1' },
            ],
        };
        await page.getByRole('button', { name: 'Ações do fluxo' }).click();
        await page.getByRole('menuitem', { name: 'Importar JSON' }).click();
        await page.getByLabel('Conteúdo JSON').fill(JSON.stringify(document));
        await page.getByRole('button', { name: 'Validar JSON' }).click();
        await page
            .getByRole('button', { name: 'Confirmar importação' })
            .click();
        await expect(organize).toBeEnabled();
        const readGraph = async (): Promise<FlowGraph> =>
            (await (await page.request.get(`${endpoint}/assistant`)).json())
                .data.flow.graph;
        const before = await readGraph();
        expect(
            before.nodes.every(
                ({ position }) => position.x === 80 && position.y === 80,
            ),
        ).toBeTruthy();
        const other = await context.newPage();
        await other.goto(endpoint);
        await expect(
            other.getByRole('button', { name: 'Auto-organizar', exact: true }),
        ).toBeDisabled();
        await other.close();

        await organize.focus();
        await page.keyboard.press('Enter');
        await expect(organize).toBeEnabled();
        await page.getByRole('button', { name: 'Salvar', exact: true }).click();
        await expect
            .poll(async () => {
                const graph = await readGraph();

                return new Set(
                    graph.nodes.map(
                        ({ position }) => `${position.x},${position.y}`,
                    ),
                ).size;
            })
            .toBe(4);
        await expect(
            page.getByText('Todas as alterações salvas'),
        ).toBeVisible();
        const after = await readGraph();
        // The existing save serializer adds defaults to imported graphs.
        expect(after.edges).toHaveLength(before.edges.length);
        expect(after.edges).toMatchObject(before.edges);
        expect(after.nodes).toHaveLength(before.nodes.length);
        expect(after.nodes).toMatchObject(
            before.nodes.map(({ id, type, data }) => ({ id, type, data })),
        );
        const blocks = page.locator('.vue-flow__node');
        await expect(blocks).toHaveCount(4);
        const bounds = await blocks.evaluateAll((elements) =>
            elements.map((element) => {
                const { x, y, width, height } = element.getBoundingClientRect();

                return { x, y, width, height };
            }),
        );

        for (let index = 0; index < bounds.length; index++) {
            const a = bounds[index];

            for (const b of bounds.slice(index + 1)) {
                expect(
                    a.x + a.width <= b.x ||
                        b.x + b.width <= a.x ||
                        a.y + a.height <= b.y ||
                        b.y + b.height <= a.y,
                ).toBeTruthy();
            }
        }

        const canvasBounds = (await page
            .locator('.canvas-flow')
            .boundingBox())!;
        const toolbarBounds = (await page
            .locator('.canvas-top')
            .boundingBox())!;
        const controlsBounds = (await page
            .locator('.vue-flow__controls')
            .boundingBox())!;

        for (const bound of bounds) {
            expect(bound.x).toBeGreaterThanOrEqual(canvasBounds.x);
            expect(bound.x + bound.width).toBeLessThanOrEqual(
                canvasBounds.x + canvasBounds.width,
            );
            expect(bound.y).toBeGreaterThanOrEqual(
                toolbarBounds.y + toolbarBounds.height,
            );
            expect(bound.y + bound.height).toBeLessThanOrEqual(
                controlsBounds.y,
            );
        }

        const buttonBounds = (await organize.boundingBox())!;
        expect(buttonBounds.x).toBeGreaterThanOrEqual(0);
        expect(buttonBounds.x + buttonBounds.width).toBeLessThanOrEqual(width);
        await page.screenshot({
            path: `artifacts/flow-auto-organize-${width}.png`,
        });
        await page.reload();
        await expect(organize).toBeEnabled();
        expect(await readGraph()).toEqual(after);
        await organize.click();
        await expect(organize).toBeEnabled();
        await page.getByRole('button', { name: 'Salvar', exact: true }).click();
        await expect(
            page.getByText('Todas as alterações salvas'),
        ).toBeVisible();
        expect((await readGraph()).nodes).toEqual(after.nodes);
    });
}

test('changes made while a save is in flight are saved afterwards', async ({
    page,
}) => {
    const endpoint = await createFlow(page);
    let delayed = false;
    await page.route('**/editor-state', async (route) => {
        if (!delayed) {
            delayed = true;
            await new Promise((resolve) => setTimeout(resolve, 1200));
        }

        await route.continue();
    });
    const firstSave = page.waitForRequest(
        (request) =>
            request.url().endsWith('/editor-state') &&
            request.method() === 'PUT',
    );
    await page.getByLabel('Nome do fluxo').fill('Primeira alteração');
    await firstSave;
    await expect(page.getByLabel('Nome do fluxo')).toBeEnabled();
    await page.getByLabel('Nome do fluxo').fill('Alteração mais recente');
    await page.getByRole('button', { name: 'Salvar', exact: true }).click();
    await expect
        .poll(
            async () =>
                (await (await page.request.get(`${endpoint}/assistant`)).json())
                    .data.flow.name,
            { timeout: 10000 },
        )
        .toBe('Alteração mais recente');
    await expect(page.getByText('Todas as alterações salvas')).toBeVisible();
});

test('editor guides configuration and keeps the canvas selection when returning from AI', async ({
    page,
}) => {
    await createFlow(page);
    const canvas = page.getByRole('region', { name: 'Canvas do fluxo' });
    const start = canvas.locator('.node-start');
    await start.getByRole('button', { name: /Adicionar bloco após/ }).click();
    await canvas.getByRole('button', { name: 'Conteúdo', exact: true }).click();
    const content = canvas.locator('.node-content');
    await expect(content).toHaveClass(/flow-node--selected/);
    const panel = page.locator('.settings-panel');
    await page
        .getByRole('button', { name: 'Adicione uma mensagem ou arquivo.' })
        .click();
    await expect(
        panel.getByRole('button', { name: 'Texto', exact: true }),
    ).toBeFocused();
    await page.keyboard.press('Enter');
    await panel
        .getByRole('textbox', { name: 'Texto da mensagem 1' })
        .fill('Qual é o seu curso?');
    await content.getByRole('button', { name: /Adicionar bloco após/ }).click();
    await canvas
        .getByRole('button', { name: 'Aguardar Resposta', exact: true })
        .click();

    const field = panel.getByLabel('Salvar resposta no campo');
    await page
        .getByRole('button', {
            name: 'Escolha o campo de destino e o prazo de resposta.',
        })
        .click();
    await expect(field).toBeFocused();
    await field.selectOption({ label: 'Curso IA' });
    await canvas
        .getByRole('button', { name: 'Adicionar bloco', exact: true })
        .click();
    await canvas.getByRole('button', { name: 'IA', exact: true }).click();
    await page
        .getByRole('button', { name: 'Preencha as instruções da IA.' })
        .click();
    const prompt = page.getByRole('textbox', {
        name: 'O que a IA deve fazer?',
    });
    await expect(prompt).toBeFocused();
    await prompt.fill('Responda com clareza.');
    const viewport = page.locator('.vue-flow__transformationpane');
    const transform = await viewport.evaluate(
        (element) => getComputedStyle(element).transform,
    );
    await page.getByRole('button', { name: 'Expandir configuração' }).click();
    await page.getByRole('button', { name: 'Voltar ao painel' }).click();
    await expect(canvas.locator('.node-ai')).toHaveClass(/flow-node--selected/);
    await page.getByRole('button', { name: 'Fechar painel' }).click();
    await expect
        .poll(() =>
            viewport.evaluate((element) => getComputedStyle(element).transform),
        )
        .toBe(transform);
    await canvas.getByText('Ocorrências e execuções', { exact: true }).click();
    await expect(
        canvas.getByRole('button', { name: 'Consultar ocorrências' }),
    ).toBeVisible();
    await canvas.getByText('Ocorrências e execuções', { exact: true }).click();
    await page.getByRole('button', { name: 'Salvar', exact: true }).click();
    await expect(page.getByText('Todas as alterações salvas')).toBeVisible();
    await page.getByRole('button', { name: 'Ativar', exact: true }).click();
    await expect(page.getByText('Ativo', { exact: true })).toBeVisible();
    const startNode = start.locator('..');
    await startNode.focus();
    await page.keyboard.press('Enter');
    await panel.getByRole('button', { name: 'Fechar painel' }).click();
    await expect(panel).toBeHidden();
    await expect(startNode).toBeFocused();
});

test('manual save shows loading immediately and confirms only after the server responds', async ({
    page,
}) => {
    const endpoint = await createFlow(page);
    let release!: () => void;
    const pending = new Promise<void>((resolve) => {
        release = resolve;
    });
    await page.route(`**${endpoint}/editor-state`, async (route) => {
        await pending;
        await route.continue();
    });
    await page.getByLabel('Nome do fluxo').fill('Salvamento manual confirmado');
    await page
        .getByRole('button', { name: 'Salvar', exact: true })
        .click();
    await expect(
        page.getByRole('button', { name: 'Salvando...', exact: true }),
    ).toBeDisabled();
    await expect(
        page.getByRole('button', { name: 'Ativar', exact: true }),
    ).toBeDisabled();
    await expect(
        page.getByText('Fluxo salvo com sucesso.', { exact: true }),
    ).toHaveCount(0);
    release();
    await expect(
        page.getByText('Fluxo salvo com sucesso.', { exact: true }),
    ).toBeVisible();
    await expect(
        page.getByRole('button', { name: 'Salvar', exact: true }),
    ).toBeEnabled();
});

test('validation errors keep local changes and do not retry on the next poll', async ({
    page,
}) => {
    const endpoint = await createFlow(page);
    let requests = 0;
    await page.route(`**${endpoint}/editor-state`, async (route) => {
        requests++;
        await route.fulfill({
            status: 422,
            json: {
                message: 'Nome inválido.',
                errors: { name: ['Informe um nome válido.'] },
            },
        });
    });
    await page.getByLabel('Nome do fluxo').fill('Nome local preservado');
    await page
        .getByRole('button', { name: 'Salvar', exact: true })
        .click();
    await expect(
        page.getByText('Informe um nome válido.', { exact: true }),
    ).toBeVisible();
    await expect(page.getByLabel('Nome do fluxo')).toBeFocused();
    await expect(
        page.getByRole('button', { name: 'Salvar', exact: true }),
    ).toBeEnabled();
    await page.waitForTimeout(6500);
    expect(requests).toBe(1);
    await expect(page.getByLabel('Nome do fluxo')).toHaveValue(
        'Nome local preservado',
    );
    await page.getByLabel('Nome do fluxo').fill('Nome corrigido');
    await expect.poll(() => requests).toBe(2);
    await expect(
        page.getByText('Fluxo salvo com sucesso.', { exact: true }),
    ).toHaveCount(0);
});

test('activation and deactivation release loading after invalid responses and connection errors', async ({
    page,
}) => {
    const endpoint = await createFlow(page);
    let release!: () => void;
    const pending = new Promise<void>((resolve) => {
        release = resolve;
    });
    let requests = 0;
    await page.route(`**${endpoint}/activate`, async (route) => {
        requests++;
        await pending;
        await route.fulfill({
            status: 502,
            contentType: 'text/html',
            body: '<html>Bad gateway</html>',
        });
    });
    await page.getByRole('button', { name: 'Ativar', exact: true }).click();
    await expect(
        page.getByRole('button', { name: 'Ativando...', exact: true }),
    ).toBeDisabled();
    await expect(
        page.getByRole('button', { name: 'Salvar', exact: true }),
    ).toBeDisabled();
    await expect(
        page.getByText('Fluxo ativado com sucesso.', { exact: true }),
    ).toHaveCount(0);
    release();
    await expect(
        page.getByText(/O servidor retornou uma resposta inválida/),
    ).toBeVisible();
    await expect(
        page.getByRole('button', { name: 'Ativar', exact: true }),
    ).toBeEnabled();
    expect(requests).toBe(1);
    await page.getByRole('button', { name: 'Fechar notificação' }).click();
    await page.route(`**${endpoint}/activate`, (route) =>
        route.fulfill({ json: { data: { is_active: true } } }),
    );
    await page.getByRole('button', { name: 'Ativar', exact: true }).click();
    await expect(
        page.getByText('Fluxo ativado com sucesso.', { exact: true }),
    ).toBeVisible();
    await page.getByRole('button', { name: 'Fechar notificação' }).click();
    await page.route(`**${endpoint}/deactivate`, (route) =>
        route.abort('connectionfailed'),
    );
    await page.getByRole('button', { name: 'Inativar', exact: true }).click();
    await expect(
        page.getByRole('button', { name: 'Inativando...', exact: true, includeHidden: true }),
    ).toBeDisabled();
    await page
        .getByRole('dialog')
        .getByRole('button', { name: 'Confirmar', exact: true })
        .click();
    await expect(
        page.getByText(/Não foi possível conectar ao servidor/),
    ).toBeVisible();
    await expect(
        page.getByRole('button', { name: 'Inativar', exact: true }),
    ).toBeEnabled();
    await expect(
        page.getByText('Fluxo inativado com sucesso.', { exact: true }),
    ).toHaveCount(0);
});

test('leaving the editor asks before discarding unsaved edits', async ({ page }) => {
    const endpoint = await createFlow(page);
    await page.getByLabel('Nome do fluxo').fill('Alteração descartada');
    await page.getByRole('button', { name: 'Voltar para Fluxos', exact: true }).click();
    const dialog = page.getByRole('dialog');
    await expect(dialog.getByText('Descartar as alterações não salvas e sair?')).toBeVisible();
    await dialog.getByRole('button', { name: 'Cancelar', exact: true }).click();
    await expect(page.getByLabel('Nome do fluxo')).toHaveValue('Alteração descartada');
    await page.getByRole('button', { name: 'Voltar para Fluxos', exact: true }).click();
    await dialog.getByRole('button', { name: 'Confirmar', exact: true }).click();
    await expect(page).toHaveURL(/\/flows$/);
    const state = (await (await page.request.get(endpoint + '/assistant')).json()).data;
    expect(state.flow.name).toBe('Novo fluxo');
    expect(state.session).toBeNull();
});
