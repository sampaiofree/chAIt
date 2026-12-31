import { expect, test } from '@playwright/test';
import type { Page, TestInfo } from '@playwright/test';

async function inspectPage(page: Page, testInfo: TestInfo, path: string) {
    const response = await page.goto(path);

    if (page.url().includes('/user/confirm-password')) {
        await page.getByLabel('Senha', { exact: true }).fill('password');
        await page
            .getByRole('button', { name: 'Confirmar', exact: true })
            .click();
        await expect(page).toHaveURL(/settings\/security$/);
    }

    expect(response?.ok(), path).toBe(true);
    await expect(page.locator('#app-startup')).toHaveCount(0);
    await expect(page.locator('h1').first()).toBeVisible();
    const id = new URL(page.url()).pathname.split('/').pop();

    await page.evaluate(() => document.fonts.ready.then(() => undefined));

    for (const width of [390, 768, 1024, 1440]) {
        await page.setViewportSize({ width, height: 900 });

        for (const theme of ['light', 'dark']) {
            await page.evaluate(
                (theme) =>
                    document.documentElement.classList.toggle(
                        'dark',
                        theme === 'dark',
                    ),
                theme,
            );
            await page.screenshot({
                path: testInfo.outputPath(`${id}-${width}-${theme}.png`),
                animations: 'disabled',
            });
            const overflow = await page.evaluate(() => {
                const area =
                    document.querySelector('.app-page') ??
                    document.documentElement;

                return Math.max(
                    area.scrollWidth - area.clientWidth,
                    document.documentElement.scrollWidth - innerWidth,
                );
            });
            expect
                .soft(overflow, `${path} @ ${width}px (${theme})`)
                .toBeLessThanOrEqual(1);
        }
    }
}
async function login(page: Page, email: string, base = '') {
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
    await page.goto(base + '/login');
    await page.getByLabel('E-mail', { exact: true }).fill(email);
    await page.getByLabel('Senha', { exact: true }).fill('password');
    await page.getByRole('button', { name: 'Entrar', exact: true }).click();
    await expect(page).toHaveURL(/\/(dashboard|agencia\/clientes)$/);
}
test('public forms fit small and large screens', async ({ page }, testInfo) => {
    for (const path of [
        '/login',
        '/register',
        '/forgot-password',
        '/reset-password/test-token?email=admin%40example.test',
        '/exclusao-de-conta',
        '/suporte',
        '/privacidade',
        '/termos',
    ]) {
        await inspectPage(page, testInfo, path);
    }
});
test('registration associates validation errors with the name and the confirmation code', async ({
    page,
}, testInfo) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/register');
    const name = page.getByLabel('Nome', { exact: true });
    const submit = page.getByRole('button', { name: 'Criar conta' });
    await name.fill('a'.repeat(256));
    await page
        .getByLabel('E-mail', { exact: true })
        .fill('registration-ux@example.test');
    await page.getByLabel('Senha', { exact: true }).fill('TesteCadastro-123!');
    await page
        .getByLabel('Confirmar senha', { exact: true })
        .fill('TesteCadastro-123!');
    await page.getByRole('checkbox').check();
    await submit.click();
    await expect(name).toHaveAttribute('aria-invalid', 'true');
    await expect(name).toHaveAccessibleDescription(/.+/);
    await name.fill('Cadastro de teste');
    await submit.click();
    await expect(page).toHaveURL(/register\/confirm$/);
    await inspectPage(page, testInfo, '/register/confirm');
    const code = page.getByLabel('Código', { exact: true });
    await code.fill('123');
    await page.getByRole('button', { name: 'Confirmar cadastro' }).click();
    await expect(code).toHaveAttribute('aria-invalid', 'true');
    await expect(code).toHaveAccessibleDescription(/.+/);
});

test('workspace settings and lists fit their content area', async ({
    page,
}, testInfo) => {
    test.setTimeout(90000);
    await login(page, 'admin@example.test');
    const link = await page
        .getByRole('link', { name: 'Fluxos', exact: true })
        .getAttribute('href');
    expect(link).toMatch(/\/workspaces\/\d+\/flows$/);
    const base = link!.replace(/\/flows$/, '');

    for (const path of [
        'profile',
        'appearance',
        'privacy',
        'workspace',
        'team',
        'contact-data',
        'whatsapp',
        'openai',
        'webhooks',
        'security',
    ]) {
        await inspectPage(page, testInfo, '/settings/' + path);
    }

    for (const path of [
        'flows',
        'flow-triggers',
        'sequences',
        'campaigns',
        'leads',
    ]) {
        await inspectPage(page, testInfo, base + '/' + path);
    }

    await page.goto(base + '/flows');
    const search = page.getByRole('textbox', {
        name: /Buscar fluxo pelo nome/,
    });
    await search.fill('Fluxo de teste');
    await expect(
        page.getByText('Busca em todas as pastas do workspace.'),
    ).toBeVisible();
    const menu = page.getByRole('button', {
        name: 'Ações do fluxo Fluxo de teste',
        exact: true,
    });
    await menu.press('Enter');
    await page.getByRole('menuitem').first().focus();
    await page.keyboard.press('Escape');
    await expect(menu).toBeFocused();
    await expect(menu).toHaveAttribute('aria-expanded', 'false');

    await page.goto(base + '/flow-triggers');
    await page.getByRole('button', { name: 'Adicionar palavra-chave' }).click();
    const rule = page.locator('.rule').last();
    await expect(rule).toBeVisible();

    for (const width of [320, 390, 768, 1024, 1440]) {
        await page.setViewportSize({ width, height: 900 });
        await rule.scrollIntoViewIfNeeded();
        await page.screenshot({
            path: testInfo.outputPath(`rule-${width}.png`),
            animations: 'disabled',
        });
        expect
            .soft(
                await rule.evaluate((el) => el.scrollWidth - el.clientWidth),
                `regra @ ${width}`,
            )
            .toBeLessThanOrEqual(1);
    }
});
test('admin pages have one shell and fit the viewport', async ({
    page,
}, testInfo) => {
    await login(page, 'sampaio.free@gmail.com');

    for (const path of ['usuarios', 'agencias', 'exclusoes']) {
        await inspectPage(page, testInfo, '/admin/' + path);
        await expect.soft(page.locator('.app-topbar')).toHaveCount(1);
    }
});
test('agency pages fit the viewport', async ({ page, baseURL }, testInfo) => {
    const base = baseURL!.replace('127.0.0.1', 'alpha.localhost');
    await login(page, 'admin@agency.example.test', base);

    for (const path of ['clientes', 'configuracoes', 'cadastros-automaticos']) {
        await inspectPage(page, testInfo, base + '/agencia/' + path);
    }
});
