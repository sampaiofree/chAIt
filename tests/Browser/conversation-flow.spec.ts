import { expect, test } from '@playwright/test';

for (const viewport of [
    { width: 1440, height: 900 },
    { width: 360, height: 800 },
]) {
    test(`starts a flow from the composer at ${viewport.width}px and preserves the draft`, async ({
        page,
    }) => {
        await page.setViewportSize(viewport);
        const requests: { method: string; path: string; payload: unknown }[] =
            [];
        const thread = {
            id: 12,
            status: 'bot',
            assigned_to: null,
            unread_count: 0,
            unread_version: 0,
            contact: { id: 10, display_name: 'Contato para fluxo' },
        };
        await page.route('**/workspaces/*/chat-access*', (route) =>
            route.fulfill({ json: { allowed: true, status: 'connected' } }),
        );
        await page.route('**/workspaces/*/uazapi/status', (route) =>
            route.fulfill({ json: { data: { status: 'connected' } } }),
        );
        await page.route('**/workspaces/*/conversations**', (route) => {
            const request = route.request();
            const path = new URL(request.url()).pathname;
            if (path.endsWith('/flows')) {
                if (request.method() === 'GET') {
                    return route.fulfill({
                        json: { data: [{ id: 43, name: 'Boas-vindas' }] },
                    });
                }
                requests.push({
                    method: request.method(),
                    path,
                    payload: request.postDataJSON(),
                });
                return route.fulfill({
                    status: 201,
                    json: { data: { id: 210, status: 'running' } },
                });
            }
            if (path.endsWith('/messages')) {
                return route.fulfill({
                    json: { data: [], history_limited: false, read_version: 0 },
                });
            }
            if (path.endsWith('/avatar')) {
                return route.fulfill({ json: { data: { url: null } } });
            }
            if (request.method() === 'POST') {
                requests.push({
                    method: request.method(),
                    path,
                    payload: null,
                });
                return route.fulfill({ json: { data: {} } });
            }
            return route.fulfill({
                json: { data: [thread], selected_thread: thread },
            });
        });

        await page.goto('/login');
        await page
            .getByLabel('E-mail', { exact: true })
            .fill('admin@example.test');
        await page.getByLabel('Senha', { exact: true }).fill('password');
        await page.getByRole('button', { name: 'Entrar', exact: true }).click();
        await expect(page).toHaveURL(/\/dashboard$/);
        if (viewport.width < 768) {
            await page
                .getByRole('button', { name: /Contato para fluxo/ })
                .click();
        }

        const draft = page.getByRole('textbox', {
            name: 'Mensagem para o contato',
        });
        const trigger = page.getByRole('button', { name: 'Executar fluxo' });
        await draft.fill('Meu rascunho');
        await expect(trigger).toBeVisible();
        const composer = page.locator('form.composer');
        await expect(
            composer.locator('label.attach + button + textarea'),
        ).toHaveCount(1);
        expect(
            await composer.evaluate(
                (element) => element.scrollWidth <= element.clientWidth,
            ),
        ).toBe(true);

        await trigger.click();
        const picker = page.getByRole('dialog', { name: 'Executar fluxo' });
        await picker.getByRole('button', { name: 'Boas-vindas' }).click();
        await expect(picker).toBeHidden();
        await expect(
            page.getByText('Fluxo iniciado.', { exact: true }),
        ).toBeVisible();
        await expect(draft).toHaveValue('Meu rascunho');
        expect(requests.filter(({ path }) => !path.endsWith('/read'))).toEqual([
            {
                method: 'POST',
                path: expect.stringMatching(/\/conversations\/12\/flows$/),
                payload: { flow_id: 43 },
            },
        ]);
    });
}
