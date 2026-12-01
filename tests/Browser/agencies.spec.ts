import { expect, test } from '@playwright/test';

const port = Number(process.env.CHAIT_BROWSER_PORT || 8895);
const agencyUrl = `http://alpha.localhost:${port}`;

test('platform administrator creates and edits an agency', async ({ page }) => {
    await page.goto('/login');
    await page
        .getByLabel('E-mail', { exact: true })
        .fill('sampaio.free@gmail.com');
    await page.getByLabel('Senha', { exact: true }).fill('password');
    await page.getByRole('button', { name: 'Entrar', exact: true }).click();
    await expect(page).toHaveURL(/\/dashboard$/);
    await page.goto('/admin/agencias');
    await page
        .getByRole('button', { name: 'Nova agência', exact: true })
        .click();
    const dialog = page.getByRole('dialog');
    await dialog
        .getByLabel('Nome da agência', { exact: true })
        .fill('Agência Nova');
    await dialog.getByLabel('Domínio', { exact: true }).fill('nova.localhost');
    await dialog
        .getByLabel('Nome do administrador', { exact: true })
        .fill('Dona Nova');
    await dialog
        .getByLabel('E-mail do administrador', { exact: true })
        .fill('dona@nova.example.test');
    await dialog
        .getByLabel('WhatsApp com DDI', { exact: true })
        .fill('5511999999999');
    await dialog
        .getByLabel('Senha inicial', { exact: true })
        .fill('senha-inicial-123');
    await dialog
        .getByLabel('Confirmar senha', { exact: true })
        .fill('senha-inicial-123');
    await dialog
        .getByRole('button', { name: 'Salvar agência', exact: true })
        .click();
    await expect(dialog).toHaveCount(0);
    await expect(page.getByText('Agência Nova', { exact: true })).toBeVisible();
    await page.getByRole('link', { name: 'Editar Agência Nova' }).click();
    await dialog
        .getByLabel('Nome da agência', { exact: true })
        .fill('Agência Nova Atualizada');
    await dialog
        .getByRole('button', { name: 'Salvar agência', exact: true })
        .click();
    await expect(
        page.getByText('Agência Nova Atualizada', { exact: true }),
    ).toBeVisible();
});

test('agency branding portfolio and settings work on desktop and mobile', async ({
    page,
}, testInfo) => {
    const errors: string[] = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.goto(`${agencyUrl}/login`);
    await expect(page.locator('.app-brand')).toHaveAttribute(
        'aria-label',
        'Agência Aurora',
    );
    await expect(page).toHaveTitle('Entrar - Agência Aurora');
    await expect(
        page.getByRole('link', { name: 'Fazer cadastro' }),
    ).toHaveCount(0);
    await page
        .getByLabel('E-mail', { exact: true })
        .fill('admin@agency.example.test');
    await page.getByLabel('Senha', { exact: true }).fill('password');
    await page.getByRole('button', { name: 'Entrar', exact: true }).click();
    await expect(page).toHaveURL(/\/agencia\/clientes$/);
    await expect(
        page.getByRole('heading', { name: 'Sua carteira está vazia' }),
    ).toBeVisible();
    await page
        .getByRole('button', { name: 'Novo cliente', exact: true })
        .click();
    const dialog = page.getByRole('dialog');
    await dialog
        .getByLabel('Nome do cliente / workspace', { exact: true })
        .fill('Pizzaria Aurora');
    await dialog
        .getByLabel('E-mail do administrador do cliente', { exact: true })
        .fill('pizzaria@cliente.example.test');
    await dialog
        .getByLabel('Nome do administrador', { exact: true })
        .fill('Dona Pizzaria');
    await dialog
        .getByLabel('WhatsApp com DDI', { exact: true })
        .fill('5511999999999');
    await dialog
        .getByLabel('Senha inicial', { exact: true })
        .fill('senha-inicial-123');
    await dialog
        .getByLabel('Confirmar senha', { exact: true })
        .fill('senha-inicial-123');
    await dialog
        .getByRole('button', { name: 'Criar cliente', exact: true })
        .click();
    await expect(dialog).toHaveCount(0);
    await expect(
        page.getByText('Pizzaria Aurora', { exact: true }),
    ).toBeVisible();
    await page
        .getByRole('link', { name: 'Configurações da agência', exact: true })
        .click();
    await expect(
        page.getByRole('heading', { name: 'Envio de e-mails', exact: true }),
    ).toBeVisible();
    await expect(
        page.getByRole('button', { name: 'Enviar teste ao meu e-mail' }),
    ).toBeDisabled();
    await page
        .getByLabel('Servidor SMTP', { exact: true })
        .fill('smtp.example.test');
    await page.getByLabel('Usuário', { exact: true }).fill('aurora');
    await page
        .getByLabel('Senha SMTP', { exact: true })
        .fill('segredo-de-teste');
    await page
        .getByLabel('E-mail do remetente', { exact: true })
        .fill('noreply@aurora.example.test');
    await page
        .getByRole('button', { name: 'Salvar SMTP', exact: true })
        .click();
    await expect(
        page.getByText('SMTP salvo. Envie um teste para verificar a conexão.', {
            exact: true,
        }),
    ).toBeVisible();
    await expect(page.getByLabel('Senha SMTP', { exact: true })).toHaveValue(
        '',
    );
    await expect(
        page.getByRole('button', { name: 'Enviar teste ao meu e-mail' }),
    ).toBeEnabled();

    for (const colorScheme of ['light', 'dark'] as const) {
        await page.emulateMedia({ colorScheme });

        for (const width of [390, 1440]) {
            await page.setViewportSize({ width, height: 900 });
            expect(
                await page
                    .locator('.agency-page')
                    .evaluate((el) => el.scrollWidth <= el.clientWidth),
            ).toBe(true);
            await page.screenshot({
                path: testInfo.outputPath(
                    `agency-settings-${colorScheme}-${width}.png`,
                ),
                fullPage: true,
                animations: 'disabled',
            });
        }
    }

    expect(errors).toEqual([]);
});

test('agency support and legal links use the agency identity', async ({
    page,
}) => {
    await page.goto(`${agencyUrl}/suporte`);
    await expect(
        page.getByRole('link', { name: /Envie um e-mail/ }),
    ).toHaveAttribute('href', 'mailto:suporte@alpha.localhost');
    await expect(page.locator('footer')).toContainText('Agência Aurora');
    expect(await page.locator('body').innerText()).not.toContain('CHAIT');
    await page.goto(`${agencyUrl}/login`);
    await expect(
        page.getByRole('link', { name: 'Termos', exact: true }),
    ).toHaveAttribute('href', 'https://alpha.localhost/documentos/termos');
});
