import { test, expect } from '@playwright/test';
import type { Page } from '@playwright/test';

async function login(page: Page) {
    await page.route('**/workspaces/*/uazapi/status', (route) =>
        route.fulfill({
            json: {
                data: {
                    status: 'connected',
                    phone: '+5511999999999',
                    provider_available: true,
                },
            },
        }),
    );
    await page.route('**/workspaces/*/conversations**', (route) => {
        if (new URL(route.request().url()).pathname.endsWith('/messages')) {
            return route.fulfill({
                json: { data: [], history_limited: false },
            });
        }

        if (new URL(route.request().url()).pathname.endsWith('/avatar')) {
            return route.fulfill({ json: { data: { url: null } } });
        }

        if (new URL(route.request().url()).pathname.endsWith('/read')) {
            return route.fulfill({
                json: { data: { unread_count: 0, unread_version: 0 } },
            });
        }

        const thread = {
            id: 1,
            status: 'bot',
            last_message_at: null,
            unread_count: 0,
            unread_version: 0,
            assigned_to: null,
            notes: [],
            contact: {
                id: 1,
                display_name: 'Contato de teste',
                phone: '+5511999999999',
                email: null,
                cpf: null,
                tags: [],
                custom_fields: [],
            },
        };

        return route.fulfill({
            json: { data: [thread], selected_thread: thread },
        });
    });
    await page.goto('/login');
    await page.getByLabel('E-mail', { exact: true }).fill('admin@example.test');
    await page.getByLabel('Senha', { exact: true }).fill('password');
    await page.getByRole('button', { name: 'Entrar', exact: true }).click();
    await expect(page).toHaveURL(/\/dashboard$/);
    const flows = await page
        .getByRole('link', { name: 'Fluxos', exact: true })
        .getAttribute('href');
    expect(flows).toMatch(/\/workspaces\/\d+\/flows$/);

    return flows!.replace(/\/flows$/, '');
}
async function noOverflow(page: Page) {
    expect(
        await page.evaluate(
            () => document.documentElement.scrollWidth <= window.innerWidth,
        ),
    ).toBe(true);
}

for (const width of [390, 1440]) {
    test(`campaign confirmation and controls at ${width}px`, async ({
        page,
    }, testInfo) => {
        await page.setViewportSize({ width, height: 900 });
        const workspace = await login(page);
        await page.goto(`${workspace}/campaigns`);
        await expect(
            page.getByRole('heading', { name: 'Campanhas', exact: true }),
        ).toBeVisible();
        await page
            .getByRole('button', { name: 'Nova campanha', exact: true })
            .click();
        await page
            .getByLabel('Nome', { exact: true })
            .fill(`Campanha de teste ${width}px`);
        await page
            .getByRole('combobox', { name: 'Fluxo', exact: true })
            .selectOption({ label: 'Acompanhamento publicado' });
        await page
            .getByRole('button', { name: 'Selecionar etiquetas', exact: true })
            .click();
        const tag = page.getByRole('checkbox', {
            name: 'Interesse IA',
            exact: true,
        });
        await tag.check();
        await page
            .getByRole('button', { name: 'Concluir', exact: true })
            .click();
        await expect(page.locator('.lead-tag-chip')).toHaveText('Interesse IA');
        await noOverflow(page);
        await page.screenshot({
            path: testInfo.outputPath('selected-tags.png'),
            fullPage: true,
        });
        await page
            .getByRole('button', {
                name: 'Remover etiqueta Interesse IA',
                exact: true,
            })
            .click();
        await page
            .getByRole('button', { name: 'Selecionar etiquetas', exact: true })
            .click();
        await expect(tag).not.toBeChecked();
        await page.keyboard.press('Escape');
        await expect(
            page.getByRole('dialog', { name: 'Selecionar etiquetas' }),
        ).not.toBeVisible();
        await expect(page.locator('.lead-tag-chip')).toHaveCount(0);
        await expect(
            page.getByRole('combobox', { name: 'Janela de 24 horas' }),
        ).toHaveValue('all');
        await page
            .getByRole('button', { name: 'Contar e visualizar público' })
            .click();
        await expect(page.getByText('1 leads selecionados')).toBeVisible();
        await page.getByLabel('Confirmo a seleção de toda a base.').check();
        await page.getByLabel(/Confirmo o público de 1 leads/).check();
        await noOverflow(page);
        await page.screenshot({
            path: testInfo.outputPath('creation.png'),
            fullPage: true,
        });
        await page
            .getByRole('button', { name: 'Confirmar início', exact: true })
            .click();
        await expect(page).toHaveURL(/campaigns\/\d+$/);
        await expect(
            page.getByRole('heading', {
                name: 'Progresso do público confirmado',
            }),
        ).toBeVisible();
        await expect(page.getByText('Pendente:')).toBeVisible();
        await page.getByRole('button', { name: 'Pausar', exact: true }).click();
        await expect(page.getByText(/Pausada ·/)).toBeVisible();
        await page
            .getByRole('button', { name: 'Retomar', exact: true })
            .click();
        await expect(page.getByText(/Na fila ·/)).toBeVisible();
        await page
            .getByRole('button', { name: 'Cancelar', exact: true })
            .click();
        await page
            .getByRole('dialog')
            .getByRole('button', { name: 'Confirmar', exact: true })
            .click();
        await expect(page.getByText(/Cancelada ·/)).toBeVisible();
        await noOverflow(page);
        await page.screenshot({
            path: testInfo.outputPath('detail.png'),
            fullPage: true,
        });
    });
}
