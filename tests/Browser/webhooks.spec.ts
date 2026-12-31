import { test, expect } from '@playwright/test';
import type { Page } from '@playwright/test';

async function login(page: Page, email = 'admin@example.test') {
    await page.route('**/workspaces/*/uazapi/status', (route) =>
        route.fulfill({
            json: { data: { status: 'connected', provider_available: false } },
        }),
    );
    await page.route('**/workspaces/*/conversations**', (route) =>
        route.fulfill({
            json: { data: [], selected_thread: null, history_limited: false },
        }),
    );
    await page.goto('/login');
    await page.getByLabel('E-mail', { exact: true }).fill(email);
    await page.getByLabel('Senha', { exact: true }).fill('password');
    await page.getByRole('button', { name: 'Entrar', exact: true }).click();
    await expect(page).toHaveURL(/\/dashboard$/);
}
async function create(page: Page, name: string) {
    await page
        .getByRole('link', { name: 'Configurações', exact: true })
        .click();
    await expect(page).toHaveURL(/\/settings\/profile$/);
    await expect(
        page
            .getByRole('navigation', { name: 'Menu principal' })
            .getByRole('link', { name: 'Webhooks', exact: true }),
    ).toHaveCount(0);
    await page
        .getByRole('navigation', { name: 'Seções de configurações' })
        .getByRole('link', { name: 'Webhooks', exact: true })
        .click();
    await expect(page).toHaveURL(/\/settings\/webhooks$/);
    await expect(
        page.getByRole('link', { name: 'Webhooks', exact: true }),
    ).toHaveAttribute('aria-current', 'page');
    await page
        .getByRole('button', { name: 'Criar Webhook', exact: true })
        .first()
        .click();
    const dialog = page.getByRole('dialog');
    await dialog.getByLabel('Nome do Webhook').fill(name);
    await dialog
        .getByRole('button', { name: 'Criar Webhook', exact: true })
        .click();
    await expect(page).toHaveURL(/\/webhooks\/\d+$/);
    await expect(
        page.getByRole('link', { name: 'Webhooks', exact: true }),
    ).toHaveAttribute('aria-current', 'page');
    await expect(
        page
            .getByRole('navigation', { name: 'Menu principal' })
            .getByRole('link', { name: 'Configurações', exact: true }),
    ).toHaveAttribute('aria-current', 'page');
    await expect(page.locator('.topbar-title')).toHaveText('Configurações');
}
async function pick(page: Page, field: string, query: string, option: string) {
    const input = page.getByRole('combobox', { name: field, exact: true });
    await input.click();
    await input.fill(query);
    await page.getByRole('option', { name: option, exact: true }).click();
    await expect(input).toHaveValue(option);
}

async function configure(page: Page) {
    await page.getByLabel('JSON de exemplo').fill(
        JSON.stringify(
            {
                compradores: [
                    {
                        telefone: '5527999999999',
                        nome: 'Maria',
                        email: 'maria@example.com',
                    },
                ],
                compra: { status: 'approved', produto: 'Curso' },
            },
            null,
            2,
        ),
    );
    await page
        .getByRole('button', { name: 'Identificar campos', exact: true })
        .click();
    await expect(page.getByRole('status').first()).toHaveText(
        'Estrutura identificada.',
    );
    await page
        .getByRole('button', { name: 'Adicionar mapeamento', exact: true })
        .click();
    await pick(page, 'Origem 1', 'telefone', 'compradores[0].telefone');
    await page
        .getByRole('button', { name: 'Adicionar mapeamento', exact: true })
        .click();
    await pick(page, 'Origem 2', 'nome', 'compradores[0].nome');
}
async function chooseTag(
    page: Page,
    action: 'Adicionar' | 'Remover',
    rule = 1,
) {
    await page
        .getByRole('article', { name: `Regra ${rule}`, exact: true })
        .getByRole('button', { name: 'Adicionar ou remover tags' })
        .click();
    const dialog = page.getByRole('dialog', {
        name: 'Adicionar ou remover tags',
    });
    await dialog
        .getByRole('button', { name: `${action} tag Interesse IA` })
        .click();
    await dialog.getByRole('button', { name: 'Concluir' }).click();
}
async function noOverflow(page: Page) {
    expect(
        await page.evaluate(
            () => document.documentElement.scrollWidth <= window.innerWidth,
        ),
    ).toBe(true);
}

test('configure simulate activate capture and preserve pending edits', async ({
    page,
    request,
}) => {
    await login(page);
    await create(page, 'Compras integração');
    await expect(
        page.getByText('Estado atual:', { exact: false }),
    ).toContainText('Teste');
    await configure(page);
    await page
        .getByRole('button', { name: 'Adicionar regra', exact: true })
        .click();
    await page.getByLabel('Executar sempre', { exact: true }).uncheck();
    await pick(page, 'Campo recebido', 'status', 'compra.status');
    await page.getByLabel('Valor esperado', { exact: true }).fill('approved');
    await chooseTag(page, 'Adicionar');
    await page
        .getByRole('button', { name: 'Simular sem alterar dados', exact: true })
        .click();
    await expect(
        page.getByText('Simulado — sem alterações no CRM', { exact: true }),
    ).toBeVisible();
    await page
        .getByRole('button', { name: 'Criar campo personalizado', exact: true })
        .click();
    const dialog = page.getByRole('dialog');
    await dialog
        .getByLabel('Nome do campo', { exact: true })
        .fill('Origem Webhook');
    await dialog
        .getByRole('button', { name: 'Criar campo', exact: true })
        .click();
    await expect(dialog).toHaveCount(0);
    await expect(
        page.getByRole('combobox', { name: 'Origem 2', exact: true }),
    ).toHaveValue('compradores[0].nome');
    const target = page.getByRole('combobox', { name: 'Destino 2' });
    await target.click();
    await target.fill('origem web');
    await expect(
        page.getByRole('option', { name: 'Origem Webhook' }),
    ).toBeVisible();
    await target.press('Escape');
    await expect(target).toHaveValue('Nome');
    await page
        .getByRole('combobox', { name: /^Estado ao salvar/ })
        .selectOption('active');
    await page
        .getByRole('button', { name: 'Salvar alterações', exact: true })
        .click();
    await expect(
        page.getByRole('region', { name: 'Notificações' }).getByRole('status'),
    ).toHaveText('Configuração salva.');
    await page.reload();
    await expect(
        page.getByText('Estado atual:', { exact: false }),
    ).toContainText('Ativo');
    await expect(
        page.getByLabel('Valor esperado', { exact: true }),
    ).toHaveValue('approved');
    const url = await page
        .getByLabel('URL do Webhook', { exact: true })
        .inputValue();
    await page
        .getByRole('button', { name: 'Capturar automaticamente', exact: true })
        .click();
    await expect(
        page.getByText('Aguardando requisição até', { exact: false }),
    ).toBeVisible();
    await page
        .getByLabel('Nome do Webhook', { exact: true })
        .fill('Rascunho ainda não salvo');
    const response = await request.post(url, {
        data: {
            compradores: [{ telefone: '5527999999999', nome: 'Atualizado' }],
            compra: { status: 'approved' },
        },
    });
    expect(response.status()).toBe(200);
    expect((await response.json()).status).toBe('processed');
    await expect(page.getByLabel('JSON de exemplo')).toHaveValue(/Atualizado/, {
        timeout: 10000,
    });
    await expect(
        page.getByLabel('Nome do Webhook', { exact: true }),
    ).toHaveValue('Rascunho ainda não salvo');
    await page
        .getByRole('link', { name: 'Voltar aos Webhooks', exact: true })
        .click();
    await expect(
        page.getByRole('dialog').getByText('Descartar alterações?'),
    ).toBeVisible();
    await page.getByRole('button', { name: 'Cancelar', exact: true }).click();
    await expect(
        page.getByLabel('Nome do Webhook', { exact: true }),
    ).toHaveValue('Rascunho ainda não salvo');
    await page
        .getByRole('button', { name: 'Salvar alterações', exact: true })
        .click();
    await page
        .getByRole('button', { name: 'Apagar exemplo', exact: true })
        .click();
    await page
        .getByRole('dialog')
        .getByRole('button', { name: 'Confirmar', exact: true })
        .click();
    await expect(page.getByLabel('JSON de exemplo')).toHaveValue('');
    await expect(
        page.getByRole('combobox', { name: 'Origem 1', exact: true }),
    ).toHaveValue('compradores[0].telefone');
    await page.locator('.receipts summary').click();
    await expect(page.locator('.receipts')).toContainText('Processado');
    const workspaceList = page.url().replace(/\/\d+$/, '');
    await page
        .getByRole('link', { name: 'Voltar aos Webhooks', exact: true })
        .click();
    await expect(page).toHaveURL(workspaceList);
    await expect(
        page.getByRole('link', { name: 'Webhooks', exact: true }),
    ).toHaveAttribute('aria-current', 'page');
    await page.getByRole('link', { name: 'Perfil', exact: true }).click();
    await expect(page).toHaveURL(/\/settings\/profile$/);
    await page.goBack();
    await expect(page).toHaveURL(workspaceList);
});

test('activation and payload errors keep values next to the affected fields', async ({
    page,
}) => {
    await login(page);
    await create(page, 'Validação Webhook');
    await page
        .getByRole('combobox', { name: /^Estado ao salvar/ })
        .selectOption('active');
    await page
        .getByRole('button', { name: 'Salvar alterações', exact: true })
        .click();
    await expect(page.getByRole('alert')).toContainText(
        'Mapeie o Telefone WhatsApp',
    );
    await page.getByLabel('JSON de exemplo').fill('{oops');
    await page
        .getByRole('button', { name: 'Identificar campos', exact: true })
        .click();
    await expect(page.getByRole('alert')).toContainText('JSON inválido');
    await expect(page.getByLabel('JSON de exemplo')).toHaveValue('{oops');
    await configure(page);
    await pick(page, 'Destino 2', 'whats', 'Telefone WhatsApp');
    await page
        .getByRole('button', { name: 'Salvar alterações', exact: true })
        .click();
    await expect(page.locator('#target-1-help')).toHaveText(
        'Este destino já está mapeado.',
    );
    await pick(page, 'Destino 2', 'nome', 'Nome');
    await page
        .getByRole('button', { name: 'Adicionar regra', exact: true })
        .click();
    await chooseTag(page, 'Adicionar');
    await page
        .getByRole('button', { name: 'Adicionar regra', exact: true })
        .click();
    await chooseTag(page, 'Remover', 2);
    await expect(
        page.getByRole('status').filter({ hasText: 'Ações opostas' }),
    ).toContainText('a última regra prevalece');
});

test('test capture is automatic and does not replace unsaved JSON or mappings', async ({
    page,
    request,
}) => {
    await login(page);
    await create(page, 'Captura Teste');
    const url = await page
        .getByLabel('URL do Webhook', { exact: true })
        .inputValue();
    expect(
        (
            await request.post(url, {
                data: { phone: '5527999999999', status: 'pending' },
            })
        ).status(),
    ).toBe(200);
    await expect(page.getByLabel('JSON de exemplo')).toHaveValue(/pending/, {
        timeout: 10000,
    });
    await page
        .getByRole('button', { name: 'Adicionar mapeamento', exact: true })
        .click();
    await pick(page, 'Origem 1', 'phone', 'phone');
    await page
        .getByLabel('JSON de exemplo')
        .fill('{"phone":"5527999999999","status":"rascunho"}');
    await request.post(url, {
        data: { phone: '5527999999999', status: 'captured-again' },
    });
    await page.waitForTimeout(3300);
    await expect(page.getByLabel('JSON de exemplo')).toHaveValue(/rascunho/);
    await expect(
        page.getByRole('combobox', { name: 'Origem 1', exact: true }),
    ).toHaveValue('phone');
});

test('search across a large payload, map directly and preserve choices on Escape', async ({
    page,
}, testInfo) => {
    await login(page);
    await create(page, 'Campos aninhados');
    const sample = page.getByLabel('JSON de exemplo');
    await sample.fill(
        JSON.stringify(
            {
                campos: Array.from({ length: 450 }, (_, i) => ({
                    codigo: i,
                    unidade: 'Teste',
                })),
                cliente: {
                    endereco: { cidade: 'Curitiba' },
                    telefone: '5527999999999',
                },
                pedido: { entrega: { cidade: 'Vitória' }, situação: 'Pago' },
            },
            null,
            2,
        ),
    );
    await page.getByRole('button', { name: 'Identificar campos' }).click();
    await page.getByText('904 campos identificados', { exact: false }).click();
    const lookup = page.getByRole('searchbox', {
        name: 'Pesquisar campos identificados',
    });
    await lookup.fill('TEL cliente');
    await page.getByRole('button', { name: 'Mapear cliente.telefone' }).click();
    const first = page.getByRole('combobox', { name: 'Origem 1' });
    await expect(first).toHaveValue('cliente.telefone');
    await expect(
        page.getByRole('combobox', { name: 'Destino 1' }),
    ).toBeFocused();
    await page.getByRole('button', { name: 'Adicionar mapeamento' }).click();
    const second = page.getByRole('combobox', { name: 'Origem 2' });
    await expect(second).toBeFocused();
    await second.click();
    await expect(
        page.getByRole('option', { name: 'cliente.telefone' }),
    ).toBeAttached();
    await second.fill('cidade');
    await expect(page.getByRole('listbox').getByRole('option')).toHaveCount(2);
    await page.screenshot({
        path: testInfo.outputPath('search-results.png'),
        animations: 'disabled',
    });
    await second.press('ArrowDown');
    await second.press('Enter');
    await expect(second).toHaveValue('pedido.entrega.cidade');
    await second.click();
    await second.fill('naoexiste');
    await expect(
        page.getByText('Nenhum resultado. Tente outro termo.'),
    ).toBeVisible();
    await page.getByRole('button', { name: 'Limpar pesquisa' }).click();
    await expect(second).toHaveValue('');
    await second.press('Escape');
    await expect(second).toHaveValue('pedido.entrega.cidade');
    await pick(page, 'Destino 2', 'curso', 'Curso IA');
    await page.setViewportSize({ width: 390, height: 844 });
    await page
        .getByRole('combobox', { name: 'Ir para etapa' })
        .selectOption('rules');
    await expect(page.locator('#rules h2')).toBeInViewport();
    await page.getByRole('button', { name: 'Adicionar regra' }).click();
    await page.getByLabel('Executar sempre').uncheck();
    await pick(page, 'Campo recebido', 'situacao', 'pedido.situação');
    await page.getByLabel('Valor esperado').fill('Pago');
    await pick(page, 'Executar fluxo', 'publicado', 'Acompanhamento publicado');
    await page.getByRole('button', { name: 'Limpar Executar fluxo' }).click();
    await expect(
        page.getByRole('combobox', { name: 'Executar fluxo' }),
    ).toHaveValue('');
    await chooseTag(page, 'Adicionar');
    await page
        .getByRole('button', { name: 'Simular sem alterar dados' })
        .click();
    await expect(page.locator('#simulation')).toContainText('Regra 1');
    await expect(page.locator('#simulation')).toContainText(
        'Adicionar Interesse IA',
    );
    await expect(page.locator('#simulation')).toBeInViewport();
    await expect(
        page.getByRole('button', { name: 'Salvar alterações' }),
    ).toBeInViewport();
    await noOverflow(page);
    await page.screenshot({
        path: testInfo.outputPath('simulation-mobile.png'),
    });
    await sample.fill('{"cliente":{"telefone":"5527999999999"}}');
    await expect(page.locator('#simulation')).toHaveCount(0);
    await page.getByRole('button', { name: 'Identificar campos' }).click();
    await expect(second).toHaveValue('pedido.entrega.cidade');
    await expect(page.locator('#source-1-help')).toContainText(
        'não aparece neste exemplo',
    );
    await expect(page.locator('#condition-0-help')).toContainText(
        'pedido.situação',
    );
});

test('create the first tag from a rule, handle duplicates and keep the draft', async ({
    page,
}) => {
    await login(page);
    await page.route(
        /\/workspaces\/\d+\/webhooks\/\d+$/,
        async (route) => {
            const response = await route.fetch();
            const data = await response.json();
            data.props.tags = [];
            await route.fulfill({ response, json: data });
        },
        { times: 1 },
    );
    await create(page, 'Nova regra');
    await configure(page);
    await page
        .getByLabel('Nome do Webhook', { exact: true })
        .fill('Edição pendente');
    const addRule = page.getByRole('button', { name: 'Adicionar regra' });
    await addRule.click();
    await addRule.click();
    const second = page.getByRole('article', { name: 'Regra 2' });
    await second.getByRole('button', { name: 'Criar primeira tag' }).click();
    const dialog = page.getByRole('dialog', { name: 'Criar tag' });
    const name = dialog.getByLabel('Nome da tag');
    const submit = dialog.getByRole('button', { name: 'Criar e adicionar' });
    await expect(submit).toBeDisabled();
    await name.fill('Interesse IA');
    await submit.click();
    await expect(dialog.getByRole('alert')).toContainText('já está cadastrado');
    await name.fill('Primeira compra');
    await submit.click();
    await expect(dialog).toHaveCount(0);
    await expect(
        second.getByRole('button', {
            name: 'Desfazer adição da tag Primeira compra',
        }),
    ).toBeVisible();
    await expect(
        page.getByLabel('Nome do Webhook', { exact: true }),
    ).toHaveValue('Edição pendente');
    await expect(page.getByRole('combobox', { name: 'Origem 2' })).toHaveValue(
        'compradores[0].nome',
    );
    const first = page.getByRole('article', { name: 'Regra 1' });
    await expect(first.getByText('Primeira compra')).toHaveCount(0);
    await first.getByRole('button', { name: 'Criar tag' }).click();
    await expect(name).toHaveValue('');
    await dialog.getByRole('button', { name: 'Cancelar' }).click();
    await first
        .getByRole('button', { name: 'Adicionar ou remover tags' })
        .click();
    await expect(
        page.getByRole('button', { name: 'Adicionar tag Primeira compra' }),
    ).toHaveAttribute('aria-pressed', 'false');
});

test('tag actions can be switched, combined, saved and undone on mobile', async ({
    page,
}, testInfo) => {
    await login(page);
    await create(page, 'Seleção de tags');
    await page.setViewportSize({ width: 390, height: 844 });
    await page.getByRole('button', { name: 'Adicionar regra' }).click();
    const trigger = page.getByRole('button', {
        name: 'Adicionar ou remover tags',
    });
    await trigger.press('Enter');
    const picker = page.getByRole('dialog', {
        name: 'Adicionar ou remover tags',
    });
    const search = picker.getByRole('searchbox');
    await expect(search).toBeFocused();
    await search.fill('Cliente do webhook');
    await expect(picker).toContainText('Nenhuma tag encontrada');
    await picker.getByRole('button', { name: 'Criar tag' }).click();
    const dialog = page.getByRole('dialog', { name: 'Criar tag' });
    const name = dialog.getByLabel('Nome da tag');
    await expect(name).toBeFocused();
    await expect(name).toHaveValue('Cliente do webhook');
    await dialog.getByLabel('Cor da tag').fill('#4338ca');
    await page.screenshot({
        path: testInfo.outputPath('create-tag-mobile.png'),
        animations: 'disabled',
    });
    await dialog.getByRole('button', { name: 'Criar e adicionar' }).click();
    await expect(dialog).toHaveCount(0);
    await expect(
        page.getByRole('button', {
            name: 'Desfazer adição da tag Cliente do webhook',
        }),
    ).toBeVisible();
    await trigger.click();
    await search.fill('interesse');
    const add = picker.getByRole('button', {
        name: 'Adicionar tag Interesse IA',
    });
    const remove = picker.getByRole('button', {
        name: 'Remover tag Interesse IA',
    });
    await add.click();
    await expect(add).toHaveAttribute('aria-pressed', 'true');
    await remove.click();
    await expect(add).toHaveAttribute('aria-pressed', 'false');
    await expect(remove).toHaveAttribute('aria-pressed', 'true');
    await search.clear();
    await expect(
        picker.getByRole('button', {
            name: 'Adicionar tag Cliente do webhook',
        }),
    ).toHaveAttribute('aria-pressed', 'true');
    await noOverflow(page);
    await page.screenshot({
        path: testInfo.outputPath('tag-picker-mobile.png'),
    });
    await page.keyboard.press('Escape');
    await expect(trigger).toBeFocused();
    await page.getByRole('button', { name: 'Salvar alterações' }).click();
    await expect(page.getByRole('status')).toHaveText('Configuração salva.');
    await page.reload();
    const undoAdd = page.getByRole('button', {
        name: 'Desfazer adição da tag Cliente do webhook',
    });
    const undoRemove = page.getByRole('button', {
        name: 'Desfazer remoção da tag Interesse IA',
    });
    await expect(undoAdd).toBeVisible();
    await expect(undoRemove).toBeVisible();
    await undoRemove.click();
    await expect(undoRemove).toHaveCount(0);
    await expect(undoAdd).toBeVisible();
    await expect(trigger).toBeFocused();
});

test('webhook configuration respects themes viewports keyboard and modal behavior', async ({
    page,
}, testInfo) => {
    await login(page);
    await create(
        page,
        'Webhook com nome longo para revisão visual e acessibilidade',
    );
    await configure(page);
    await page
        .getByRole('button', { name: 'Adicionar regra', exact: true })
        .click();
    await chooseTag(page, 'Adicionar');

    const closeNotice = page.getByRole('button', {
        name: 'Fechar notificação',
    });

    if (await closeNotice.isVisible()) {
        await closeNotice.click();
    }

    await page.getByLabel('Executar sempre').uncheck();

    for (const theme of ['light', 'dark']) {
        await page.evaluate(
            (value) =>
                document.documentElement.classList.toggle(
                    'dark',
                    value === 'dark',
                ),
            theme,
        );

        for (const width of [320, 390, 768, 1024, 1280, 1440]) {
            await page.setViewportSize({ width, height: 900 });
            await noOverflow(page);
            await expect
                .poll(() =>
                    page
                        .getByRole('navigation', {
                            name: 'Seções de configurações',
                        })
                        .evaluate((nav) => {
                            const active = nav
                                .querySelector('[aria-current="page"]')!
                                .getBoundingClientRect();
                            const bounds = nav.getBoundingClientRect();

                            return (
                                active.left >= bounds.left - 1 &&
                                active.right <= bounds.right + 1
                            );
                        }),
                )
                .toBe(true);
            await page
                .locator('.app-page')
                .evaluate((element) => element.scrollTo(0, 0));
            await page.screenshot({
                path: testInfo.outputPath(
                    `webhooks-${theme}-${width}-header.png`,
                ),
                fullPage: true,
                animations: 'disabled',
            });
            await page
                .locator('.app-page')
                .evaluate((element) =>
                    element.scrollTo(0, element.scrollHeight),
                );
            await page.screenshot({
                path: testInfo.outputPath(
                    `webhooks-${theme}-${width}-tags.png`,
                ),
                fullPage: true,
                animations: 'disabled',
            });

            const jump = page.getByRole('combobox', { name: 'Ir para etapa' });

            if (await jump.isVisible()) {
                await jump.selectOption('mappings');
            } else {
                await page
                    .getByRole('navigation', { name: 'Etapas do Webhook' })
                    .getByRole('button', { name: /Campos do contato/ })
                    .click();
            }

            await expect(page.locator('#mappings h2')).toBeInViewport();
            expect(
                await page
                    .locator('.webhook-editor')
                    .evaluate((el) => el.scrollWidth <= el.clientWidth),
            ).toBe(true);
            await page.screenshot({
                path: testInfo.outputPath(`webhooks-${theme}-${width}.png`),
                fullPage: true,
                animations: 'disabled',
            });
        }
    }

    await page
        .getByRole('button', { name: 'Criar campo personalizado', exact: true })
        .click();
    const dialog = page.getByRole('dialog');
    await expect(dialog.getByLabel('Nome do campo')).toBeFocused();
    await dialog.getByLabel('Nome do campo').fill('Campo não salvo');
    await page.keyboard.press('Escape');
    await expect(page.getByRole('alertdialog')).toContainText(
        'Descartar alterações?',
    );
    await page
        .getByRole('button', { name: 'Continuar editando', exact: true })
        .click();
    await expect(dialog.getByLabel('Nome do campo')).toHaveValue(
        'Campo não salvo',
    );
});

test('agents cannot see or access Webhooks', async ({ page }) => {
    await login(page, 'agent@example.test');
    await expect(
        page.getByRole('link', { name: 'Webhooks', exact: true }),
    ).toHaveCount(0);
    await page.goto('/settings/profile');
    await expect(
        page
            .getByRole('navigation', { name: 'Seções de configurações' })
            .getByRole('link', { name: 'Webhooks', exact: true }),
    ).toHaveCount(0);
    const settingsResponse = await page.goto('/settings/webhooks');
    expect(settingsResponse?.status()).toBe(403);
    const response = await page.goto('/workspaces/1/webhooks');
    expect(response?.status()).toBe(403);
});

test('human service switch defaults off and persists independently for each webhook', async ({
    page,
}) => {
    await login(page);
    await create(page, 'Prioridade durante atendimento');
    const firstUrl = page.url();
    const permission = page.getByRole('switch', {
        name: 'Executar durante atendimento humano',
    });
    await expect(permission).not.toBeChecked();
    await permission.check();
    await page
        .getByRole('button', { name: 'Salvar alterações', exact: true })
        .click();
    await expect(page.getByRole('status').first()).toHaveText(
        'Configuração salva.',
    );
    await page.reload();
    await expect(permission).toBeChecked();
    await create(page, 'Webhook sem exceção');
    await expect(permission).not.toBeChecked();
    await page.goto(firstUrl);
    await expect(permission).toBeChecked();
    await permission.uncheck();
    await page
        .getByRole('button', { name: 'Salvar alterações', exact: true })
        .click();
    await expect(page.getByRole('status').first()).toHaveText(
        'Configuração salva.',
    );
    await page.reload();
    await expect(permission).not.toBeChecked();
});
