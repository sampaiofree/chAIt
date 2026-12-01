import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
const port = Number(process.env.CHAIT_BROWSER_PORT || 8895);
const origin = `http://registration.localhost:${port}`;

async function dismissNotices(page: Page) {
    for (const button of await page
        .getByRole('button', { name: 'Fechar notificação' })
        .all()) {
        await button.click();
    }
}

test('agency maps a purchase payload composes the phone and provisions only once', async ({
    page,
}, testInfo) => {
    const errors: string[] = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.goto(`${origin}/login`);
    await page
        .getByLabel('E-mail', { exact: true })
        .fill('admin@agency.example.test');
    await page.getByLabel('Senha', { exact: true }).fill('password');
    await page.getByRole('button', { name: 'Entrar', exact: true }).click();
    await expect(page).toHaveURL(/\/agencia\/clientes$/);
    await page.goto(`${origin}/agencia/configuracoes`);
    await page
        .getByLabel('Servidor SMTP', { exact: true })
        .fill('smtp.example.test');
    await page.getByLabel('Usuário', { exact: true }).fill('fixture');
    await page
        .getByLabel('Senha SMTP', { exact: true })
        .fill('smtp-fixture-password');
    await page
        .getByLabel('E-mail do remetente', { exact: true })
        .fill('acesso@agency.example.test');
    await page
        .getByRole('button', { name: 'Salvar SMTP', exact: true })
        .click();
    await expect(
        page.getByText('SMTP salvo. Envie um teste para verificar a conexão.', {
            exact: true,
        }),
    ).toBeVisible();
    await page.goto(`${origin}/agencia/cadastros-automaticos`);
    await page
        .getByRole('button', { name: 'Novo webhook', exact: true })
        .click();
    await page
        .getByLabel('Nome do webhook', { exact: true })
        .fill('Compras automáticas');
    await page
        .getByRole('button', { name: 'Criar webhook', exact: true })
        .click();
    await expect(
        page.getByRole('heading', {
            name: 'Configurar cadastro automático',
            exact: true,
        }),
    ).toBeVisible();
    const payload = {
        purchase: { id: 'browser-order-1', status: 'approved' },
        customer: {
            name: 'Cliente automático',
            email: 'automatico@example.test',
            ddd: '11',
            phone: '999999999',
        },
    };
    await page
        .getByLabel('JSON de exemplo', { exact: true })
        .fill(JSON.stringify(payload));
    await page
        .getByRole('button', { name: 'Carregar exemplo', exact: true })
        .click();
    await page
        .getByRole('combobox', { name: 'Campo do nome', exact: true })
        .selectOption(JSON.stringify(['customer', 'name']));
    await page
        .getByRole('combobox', { name: 'Campo do e-mail', exact: true })
        .selectOption(JSON.stringify(['customer', 'email']));
    await page
        .getByRole('combobox', { name: 'Campo do ID da operação', exact: true })
        .selectOption(JSON.stringify(['purchase', 'id']));
    await page
        .getByRole('button', { name: 'Adicionar texto fixo', exact: true })
        .click();
    await page
        .getByRole('button', { name: 'Adicionar campo recebido', exact: true })
        .click();
    await page
        .getByRole('combobox', { name: 'Campo do WhatsApp 2', exact: true })
        .selectOption(JSON.stringify(['customer', 'ddd']));
    await page
        .getByRole('button', { name: 'Adicionar campo recebido', exact: true })
        .click();
    await page
        .getByRole('combobox', { name: 'Campo do WhatsApp 3', exact: true })
        .selectOption(JSON.stringify(['customer', 'phone']));
    await page.getByLabel('Exigir condição', { exact: true }).check();
    await page
        .getByRole('combobox', { name: 'Campo da condição', exact: true })
        .selectOption(JSON.stringify(['purchase', 'status']));
    await page.getByLabel('Igual a', { exact: true }).fill('approved');
    await page
        .getByRole('button', { name: 'Simular cadastro', exact: true })
        .click();
    await expect(
        page.getByText('Simulação válida', { exact: true }),
    ).toBeVisible();
    await expect(
        page.getByText('WhatsApp final: 5511999999999', { exact: true }),
    ).toBeVisible();
    await page
        .getByRole('combobox', { name: 'Situação', exact: true })
        .selectOption('active');
    await dismissNotices(page);
    await page
        .getByRole('button', { name: 'Salvar configuração', exact: true })
        .click();
    await expect(page.getByText(/Situação salva: Ativo/)).toBeVisible();
    const path = new URL(
        await page.getByLabel('URL secreta', { exact: true }).inputValue(),
    ).pathname;
    const created = await page.request.post(origin + path, { data: payload });
    expect(created.status()).toBe(201);
    expect((await created.json()).data.status).toBe('created');
    const duplicate = await page.request.post(origin + path, { data: payload });
    expect(duplicate.status()).toBe(200);
    expect((await duplicate.json()).data.status).toBe('duplicate');
    await page
        .getByRole('button', { name: 'Atualizar histórico', exact: true })
        .click();
    await expect(
        page.getByText('Cadastro concluído', { exact: true }),
    ).toBeVisible();
    await dismissNotices(page);

    for (const colorScheme of ['light', 'dark'] as const) {
        await page.emulateMedia({ colorScheme });

        for (const width of [390, 1440]) {
            await page.setViewportSize({ width, height: 900 });
            await page
                .getByRole('heading', {
                    name: '3. Campos do cadastro',
                    exact: true,
                })
                .scrollIntoViewIfNeeded();
            expect(
                await page
                    .locator('.agency-page')
                    .evaluate(
                        (element) => element.scrollWidth <= element.clientWidth,
                    ),
            ).toBe(true);
            await page.screenshot({
                path: testInfo.outputPath(
                    `registration-mapping-${colorScheme}-${width}.png`,
                ),
                animations: 'disabled',
            });
        }
    }

    expect(errors).toEqual([]);
});

test('temporary access requires a different permanent password before entering the app', async ({
    page,
}, testInfo) => {
    const beta = `http://beta.localhost:${port}`;
    await page.goto(`${beta}/login`);
    await page
        .getByLabel('E-mail', { exact: true })
        .fill('temporario@example.test');
    await page.getByLabel('Senha', { exact: true }).fill('AcessoTeste-123!');
    await page.getByRole('button', { name: 'Entrar', exact: true }).click();
    await expect(page).toHaveURL(/\/primeiro-acesso\/senha$/);
    await expect(
        page.getByRole('heading', { name: 'Crie sua senha definitiva' }),
    ).toBeVisible();
    expect(
        (
            await page.request.get(`${beta}/dashboard`, {
                headers: { Accept: 'application/json' },
            })
        ).status(),
    ).toBe(423);
    await page.setViewportSize({ width: 390, height: 844 });
    await page.screenshot({
        path: testInfo.outputPath('temporary-password-mobile.png'),
        animations: 'disabled',
    });
    await page
        .getByLabel('Nova senha', { exact: true })
        .fill('MinhaDefinitiva-123!');
    await page
        .getByLabel('Confirmar nova senha', { exact: true })
        .fill('MinhaDefinitiva-123!');
    await page
        .getByRole('button', { name: 'Salvar senha e entrar', exact: true })
        .click();
    await expect(page).toHaveURL(/\/dashboard$/);
    expect(
        (
            await page.request.get(`${beta}/dashboard`, {
                headers: { Accept: 'application/json' },
            })
        ).status(),
    ).toBe(200);
});
