import { randomUUID } from 'node:crypto';
import { expect, test } from '@playwright/test';
import type { Locator, Page } from '@playwright/test';

async function login(page: Page) {
    await page.route('**/workspaces/*/uazapi/status', (route) =>
        route.fulfill({ json: { data: { status: 'connected' } } }),
    );
    await page.route('**/workspaces/*/conversations**', (route) =>
        route.fulfill({ json: { data: [] } }),
    );
    await page.goto('/login');
    await page.getByLabel('E-mail', { exact: true }).fill('admin@example.test');
    await page.getByLabel('Senha', { exact: true }).fill('password');
    await page.getByRole('button', { name: 'Entrar', exact: true }).click();
    await expect(page).toHaveURL(/\/dashboard$/);
}
async function fixture(
    page: Page,
    { complete = false, includeMenu = false } = {},
) {
    await login(page);
    const flowsUrl = await page
        .getByRole('link', { name: 'Fluxos', exact: true })
        .getAttribute('href');
    expect(flowsUrl).toMatch(/\/workspaces\/\d+\/flows$/);
    await page.goto(flowsUrl!);
    const workspaceUrl = flowsUrl!.replace(/\/flows$/, '');
    const csrf = await page
        .locator('meta[name="csrf-token"]')
        .getAttribute('content');
    const headers = { 'X-CSRF-TOKEN': csrf || '', Accept: 'application/json' };
    const tagResponse = await page.request.post(`${workspaceUrl}/flow-tags`, {
        headers,
        data: { name: 'Cliente VIP' },
    });
    const tag = (await tagResponse.json()).data;
    const fieldResponse = await page.request.post(
        `${workspaceUrl}/flow-fields`,
        {
            headers,
            data: { name: 'Interesse' },
        },
    );
    const field = (await fieldResponse.json()).data;
    const created = await page.request.post(flowsUrl!, {
        headers,
        data: { name: 'Condição de teste ' + Date.now() },
    });
    const flow = (await created.json()).data;
    const endpoint = `${flowsUrl}/${flow.id}`;
    const graph = {
        schema_version: 2,
        nodes: [
            {
                id: 'start',
                type: 'start',
                position: { x: 200, y: 40 },
                data: { label: 'Início' },
            },
            {
                id: 'condition',
                type: 'condition',
                position: { x: 200, y: 250 },
                data: {
                    label: 'Verificar interesse',
                    condition_operator: 'all',
                    checks: complete
                        ? [
                              { kind: 'tag', tag_id: tag.id, operator: 'has' },
                              {
                                  kind: 'field',
                                  field_id: field.id,
                                  operator: 'contains',
                                  value: 'inglês',
                              },
                          ]
                        : [],
                },
            },
            {
                id: 'yes',
                type: includeMenu ? 'menu' : 'content',
                position: { x: 80, y: 580 },
                data: includeMenu
                    ? {
                          label: 'Menu',
                          menu_format: 'numeric',
                          question: 'Escolha um assunto',
                          options: [
                              { id: 'sales', label: 'Vendas' },
                              { id: 'support', label: 'Suporte' },
                          ],
                      }
                    : {
                          label: 'Resposta Sim',
                          items: [
                              { id: 'yes-text', kind: 'text', text: 'Sim' },
                          ],
                      },
            },
            {
                id: 'no',
                type: 'content',
                position: { x: 440, y: 580 },
                data: {
                    label: 'Resposta Não',
                    items: [{ id: 'no-text', kind: 'text', text: 'Não' }],
                },
            },
        ],
        edges: [
            {
                id: 'start-condition',
                source: 'start',
                target: 'condition',
                sourceHandle: 'next',
                targetHandle: 'input',
            },
            {
                id: 'yes-edge',
                source: 'condition',
                target: 'yes',
                sourceHandle: 'yes',
                targetHandle: 'input',
            },
            {
                id: 'no-edge',
                source: 'condition',
                target: 'no',
                sourceHandle: 'no',
                targetHandle: 'input',
            },
            ...(includeMenu
                ? [
                      {
                          id: 'menu-edge',
                          source: 'yes',
                          target: 'no',
                          sourceHandle: 'option:sales',
                          targetHandle: 'input',
                          type: 'smoothstep',
                      },
                  ]
                : []),
        ],
        viewport: { x: 0, y: 0, zoom: 1 },
    };
    const token = randomUUID();
    const lock = await page.request.post(`${endpoint}/edit-lock`, {
        headers,
        data: { token },
    });
    expect((await lock.json()).data.acquired).toBe(true);
    const saved = await page.request.put(endpoint, {
        headers: { ...headers, 'X-Flow-Edit-Token': token },
        data: { name: flow.name, revision: 1, graph },
    });
    expect(saved.ok(), (await saved.text()).slice(0, 500)).toBe(true);
    const released = await page.request.delete(`${endpoint}/edit-lock`, {
        headers,
        data: { token },
    });
    expect(released.ok()).toBe(true);
    await page.goto(endpoint);
    await expect(page.getByLabel('Nome do fluxo')).toBeEnabled();
    await page.locator('.vue-flow__node[data-id="condition"]').click();
    await expect(
        page.getByRole('heading', { name: 'Verificações do contato' }),
    ).toBeVisible();

    return { endpoint, field, tag, edges: graph.edges };
}

test('condition cards configure mixed checks and preserve both connections after edits and reload', async ({
    page,
}) => {
    const { endpoint, tag, field } = await fixture(page);
    await expect(
        page.getByText('Adicione uma verificação para configurar a condição.', {
            exact: false,
        }),
    ).toBeVisible();
    await page.getByLabel('Combinar verificações').focus();
    await page.keyboard.press('Tab');
    await expect(
        page.getByRole('button', {
            name: 'Adicionar verificação',
            exact: true,
        }),
    ).toBeFocused();
    await page.keyboard.press('Space');
    await page.locator('#condition-tag-0').selectOption(String(tag.id));
    await page.locator('#condition-operator-0').selectOption('not_has');
    await page
        .getByRole('button', { name: 'Adicionar verificação', exact: true })
        .click();
    await page.locator('#condition-kind-1').selectOption('field');
    await expect(
        page.locator(
            '#condition-field-1 optgroup[label="Campos padrão"] option',
        ),
    ).toHaveCount(3);
    await page.locator('#condition-field-1').selectOption(`custom:${field.id}`);
    await page.locator('#condition-operator-1').selectOption('contains');
    await page.locator('#condition-value-1').fill('inglês');
    await page.getByLabel('Combinar verificações').selectOption('any');
    await expect(page.locator('.vue-flow__edge')).toHaveCount(3);
    await expect(
        page.locator('.vue-flow__node[data-id="condition"]'),
    ).toContainText('Pelo menos uma (OU)');
    await expect
        .poll(
            async () =>
                (
                    await (
                        await page.request.get(endpoint + '/assistant')
                    ).json()
                ).data.session?.graph.nodes.find(
                    (node: { id: string }) => node.id === 'condition',
                )?.data.checks?.[1]?.value,
        )
        .toBe('inglês');
    await page.reload();
    await page.locator('.vue-flow__node[data-id="condition"]').click();
    await expect(page.locator('#condition-value-1')).toHaveValue('inglês');
    await expect(page.locator('.vue-flow__edge')).toHaveCount(3);
    await page
        .getByRole('button', { name: 'Remover verificação 1', exact: true })
        .click();
    await expect(page.locator('.condition-check')).toHaveCount(1);
    await expect(page.locator('#condition-value-0')).toHaveValue('inglês');
    await expect(page.locator('.vue-flow__edge')).toHaveCount(3);
    await page.locator('#condition-kind-0').selectOption('tag');
    await expect(page.locator('#condition-value-0')).toHaveCount(0);
    await expect(page.locator('#condition-tag-0')).toHaveValue('');
});

test('publication shows the affected condition and inline diagnostics for an empty block', async ({
    page,
}) => {
    await fixture(page);
    await page.getByRole('button', { name: 'Publicar', exact: true }).click();
    await expect(page.getByRole('dialog')).toContainText(
        'Adicione de 1 a 50 verificações',
    );
    await page.getByRole('button', { name: 'Entendi', exact: true }).click();
    await expect(page.locator('.settings-panel [role="alert"]')).toContainText(
        'Adicione de 1 a 50 verificações',
    );
});

async function pointOnEdge(edge: Locator, fraction: number) {
    return edge.locator('.vue-flow__edge-path').evaluate((path, fraction) => {
        const line = path as SVGPathElement;
        const pointOnLine = line.getPointAtLength(
            line.getTotalLength() * fraction,
        );
        const { x, y } = pointOnLine.matrixTransform(line.getScreenCTM()!);

        return { x, y };
    }, fraction);
}

test('connections follow bottom and side handles through dragging, zoom and reload', async ({
    page,
}) => {
    const { endpoint, edges } = await fixture(page, { includeMenu: true });
    const verifyAlignment = async () => {
        for (const edge of edges) {
            const path = page.locator(
                `.vue-flow__edge[data-id="${edge.id}"] .vue-flow__edge-path`,
            );
            await expect
                .poll(
                    () =>
                        path.evaluate((element, edge) => {
                            const line = element as SVGPathElement;
                            const matrix = line.getScreenCTM()!;
                            const distanceToHandle = (
                                nodeId: string,
                                handleId: string,
                                length: number,
                            ) => {
                                const handle = document.querySelector(
                                    `.vue-flow__handle[data-nodeid="${nodeId}"][data-handleid="${handleId}"]`,
                                )!;
                                const rect = handle.getBoundingClientRect();
                                const position =
                                    handle.getAttribute('data-handlepos');
                                const point = line
                                    .getPointAtLength(length)
                                    .matrixTransform(matrix);
                                const x =
                                    position === 'right'
                                        ? rect.right
                                        : rect.left + rect.width / 2;
                                const y =
                                    position === 'bottom'
                                        ? rect.bottom
                                        : position === 'top'
                                          ? rect.top
                                          : rect.top + rect.height / 2;

                                return Math.hypot(point.x - x, point.y - y);
                            };

                            return Math.max(
                                distanceToHandle(
                                    edge.source,
                                    edge.sourceHandle,
                                    0,
                                ),
                                distanceToHandle(
                                    edge.target,
                                    edge.targetHandle,
                                    line.getTotalLength(),
                                ),
                            );
                        }, edge),
                    { message: `Conexão alinhada aos conectores: ${edge.id}` },
                )
                .toBeLessThan(2);
        }
    };

    await verifyAlignment();
    const connection = page.locator('.vue-flow__edge[data-id="yes-edge"]');
    const action = connection.locator('.flow-connection-action');
    const originalActionX = await action.getAttribute('x');

    const block = page.locator(
        '.vue-flow__node[data-id="condition"] .node-header',
    );
    const start = (await block.boundingBox())!;
    const x = start.x + start.width / 2;
    const y = start.y + start.height / 2;
    await page.mouse.move(x, y);
    await page.mouse.down();
    await page.mouse.move(x + 100, y + 50, { steps: 10 });
    await page.mouse.up();
    await expect(action).not.toHaveAttribute('x', originalActionX!);
    await verifyAlignment();

    const saved = page.waitForResponse(
        (response) =>
            response.url().endsWith(`${endpoint}/editor-state`) &&
            response.request().method() === 'PUT' &&
            response.ok(),
    );
    const viewport = page.locator('.vue-flow__transformationpane');
    const originalTransform = await viewport.getAttribute('style');
    await page.getByRole('button', { name: 'Aproximar', exact: true }).click();
    await expect(viewport).not.toHaveAttribute('style', originalTransform!);
    await verifyAlignment();
    await saved;

    await page.reload();
    await verifyAlignment();
});

test('deleting a connection saves only that removal and frees its output', async ({
    page,
}) => {
    const { endpoint } = await fixture(page);
    const edge = page.locator('.vue-flow__edge[data-id="yes-edge"]');
    const remove = edge.getByRole('button', { name: 'Excluir conexão' });
    const point = await pointOnEdge(edge, 0.25);

    await expect(remove).toBeHidden();
    await page.mouse.move(point.x, point.y);
    await expect(remove).toBeVisible();
    await remove.hover();
    await expect(remove).toBeVisible();
    await page.mouse.move(0, 0);
    await expect(remove).toBeHidden();

    await edge.focus();
    await expect(edge).toBeFocused();
    await expect(remove).toBeVisible();
    await page.keyboard.press('Enter');
    await expect(remove).toBeFocused();

    await page.mouse.click(800, 400);
    await expect(remove).toBeHidden();
    await page.mouse.click(point.x, point.y);
    await page.mouse.move(0, 0);
    await expect(remove).toBeVisible();
    const saved = page.waitForResponse(
        (response) =>
            response.url().endsWith(`${endpoint}/editor-state`) &&
            response.request().method() === 'PUT' &&
            response.ok(),
    );
    await remove.click();
    await expect(edge).toHaveCount(0);
    await saved;

    await page.reload();
    await expect(page.getByLabel('Nome do fluxo')).toBeEnabled();
    await expect(edge).toHaveCount(0);
    await expect(page.locator('.vue-flow__edge')).toHaveCount(2);
    await expect(
        page.locator('.vue-flow__edge[data-id="no-edge"]'),
    ).toBeVisible();
    await expect(page.locator('.vue-flow__node')).toHaveCount(4);

    const output = page.locator(
        '[data-nodeid="condition"][data-handleid="yes"]',
    );
    const input = page.locator('[data-nodeid="yes"][data-handleid="input"]');
    await output.dragTo(input);
    await expect(page.locator('.vue-flow__edge')).toHaveCount(3);
});

test('connection deletion is disabled when another tab holds the edit lock or the assistant runs', async ({
    page,
    context,
}) => {
    const { endpoint } = await fixture(page);
    const readOnly = await context.newPage();
    await readOnly.goto(endpoint);
    await expect(readOnly.getByText(/está editando/)).toBeVisible();
    const readOnlyEdge = readOnly.locator(
        '.vue-flow__edge[data-id="yes-edge"]',
    );
    const readOnlyPoint = await pointOnEdge(readOnlyEdge, 0.5);
    await readOnly.mouse.click(readOnlyPoint.x, readOnlyPoint.y);
    await expect(
        readOnly.getByRole('button', { name: 'Remover conexão' }),
    ).toBeDisabled();
    await expect(readOnlyEdge.locator('.flow-connection-delete')).toHaveCount(
        0,
    );
    await readOnly.close();

    await page.route(`**${endpoint}/assistant`, async (route) => {
        const response = await route.fetch();
        const body = await response.json();
        body.data.run = {
            id: 1,
            status: 'running',
            purpose: 'building',
            error: null,
        };
        await route.fulfill({ response, json: body });
    });
    await page.reload();
    await expect(
        page.getByRole('button', { name: 'Assistente IA', exact: true }),
    ).toBeEnabled();
    await expect(page.getByLabel('Nome do fluxo')).toBeDisabled();
    const edge = page.locator('.vue-flow__edge[data-id="yes-edge"]');
    const point = await pointOnEdge(edge, 0.5);
    await page.mouse.click(point.x, point.y);
    await expect(
        page.getByRole('button', { name: 'Remover conexão' }),
    ).toBeDisabled();
    await expect(edge.locator('.flow-connection-delete')).toHaveCount(0);
});

test.describe('touch canvas', () => {
    test.use({ hasTouch: true });

    test('a tap selects the connection and a second tap on the icon deletes it', async ({
        page,
    }) => {
        await fixture(page);
        const edge = page.locator('.vue-flow__edge[data-id="yes-edge"]');
        const point = await pointOnEdge(edge, 0.5);
        const remove = edge.getByRole('button', { name: 'Excluir conexão' });
        await expect(remove).toBeHidden();
        await page.touchscreen.tap(point.x, point.y);
        await expect(remove).toBeVisible();
        await remove.tap();
        await expect(edge).toHaveCount(0);
    });
});

test('condition cards remain usable with keyboard in both themes and responsive widths', async ({
    page,
}, testInfo) => {
    await fixture(page, { complete: true });

    for (const width of [1440, 1280, 1024, 768, 390]) {
        await page.setViewportSize({ width, height: 900 });

        for (const dark of [false, true]) {
            await page.evaluate(
                (value) =>
                    document.documentElement.classList.toggle('dark', value),
                dark,
            );
            await expect(page.locator('#condition-combination')).toBeVisible();
            await page.locator('#condition-combination').focus();
            await expect(page.locator('#condition-combination')).toBeFocused();
            expect(
                await page.evaluate(
                    () => document.documentElement.scrollWidth <= innerWidth,
                ),
            ).toBe(true);
            expect(
                await page
                    .locator('.settings-panel')
                    .evaluate(
                        (element) => element.scrollWidth <= element.clientWidth,
                    ),
            ).toBe(true);
            await page.screenshot({
                path: testInfo.outputPath(
                    `condition-${width}-${dark ? 'dark' : 'light'}.png`,
                ),
            });
        }
    }
});

test('resource deletion confirms data loss and explains published dependencies', async ({
    page,
}) => {
    const { endpoint, tag, field } = await fixture(page, { complete: true });
    await page.getByRole('button', { name: 'Publicar', exact: true }).click();
    await expect(page.getByRole('dialog')).toContainText('Fluxo publicado');
    await page.getByRole('button', { name: 'Entendi', exact: true }).click();
    await page.goto('/settings/contact-data');
    await page
        .getByRole('button', {
            name: `Excluir campo ${field.name}`,
            exact: true,
        })
        .click();
    await expect(page.getByRole('dialog')).toContainText(
        'Todos os valores preenchidos',
    );
    await page.getByRole('button', { name: 'Cancelar', exact: true }).click();
    await expect(
        page.getByRole('button', {
            name: `Excluir campo ${field.name}`,
            exact: true,
        }),
    ).toBeVisible();
    await page
        .getByRole('button', {
            name: `Excluir campo ${field.name}`,
            exact: true,
        })
        .click();
    await page.getByRole('button', { name: 'Confirmar', exact: true }).click();
    await expect(page.getByRole('alert')).toContainText(
        'Não é possível excluir',
    );
    await expect(page.getByRole('alert')).toContainText('Fluxo');
    await page.getByRole('tab', { name: 'Tags', exact: true }).click();
    await page
        .getByRole('button', {
            name: `Excluir etiqueta ${tag.name}`,
            exact: true,
        })
        .click();
    await page.getByRole('button', { name: 'Confirmar', exact: true }).click();
    await expect(page.getByRole('alert')).toContainText(
        'Não é possível excluir',
    );
    expect((await page.request.get(endpoint + '/assistant')).ok()).toBe(true);
});

test('unused fields and tags can be deleted with explicit confirmation', async ({
    page,
}) => {
    await login(page);
    await page.goto('/settings/contact-data');
    const name = `Campo descartável ${Date.now()}`;
    await page
        .getByRole('button', { name: 'Cadastrar campo', exact: true })
        .click();
    await page.getByRole('dialog').getByLabel('Nome do campo').fill(name);
    await page
        .getByRole('dialog')
        .getByRole('button', { name: 'Cadastrar campo', exact: true })
        .click();
    await expect(page.getByRole('dialog')).toBeHidden();
    await page
        .getByRole('button', { name: `Excluir campo ${name}`, exact: true })
        .click();
    await expect(page.getByRole('dialog')).toContainText(
        'não pode ser desfeita',
    );
    await page.getByRole('button', { name: 'Confirmar', exact: true }).click();
    await expect(
        page.getByRole('button', {
            name: `Excluir campo ${name}`,
            exact: true,
        }),
    ).toHaveCount(0);
    await expect(page.getByRole('status')).toContainText(
        'Campo e valores excluídos.',
    );
    await page.getByRole('tab', { name: 'Tags', exact: true }).click();
    const tagName = `Etiqueta descartável ${Date.now()}`;
    await page
        .getByRole('button', { name: 'Cadastrar tag', exact: true })
        .click();
    await page.getByRole('dialog').getByLabel('Nome da tag').fill(tagName);
    await page
        .getByRole('dialog')
        .getByRole('button', { name: 'Cadastrar tag', exact: true })
        .click();
    await expect(page.getByRole('dialog')).toBeHidden();
    await page
        .getByRole('button', {
            name: `Excluir etiqueta ${tagName}`,
            exact: true,
        })
        .click();
    await expect(page.getByRole('dialog')).toContainText(
        'removida dos contatos',
    );
    await page.getByRole('button', { name: 'Confirmar', exact: true }).click();
    await expect(
        page.getByRole('button', {
            name: `Excluir etiqueta ${tagName}`,
            exact: true,
        }),
    ).toHaveCount(0);
});
