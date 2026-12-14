import { expect, test } from '@playwright/test';

test('privacy preview, shortcut and saved preference stay in sync', async ({
    page,
}) => {
    await page.goto('/login');
    await page.getByLabel('E-mail', { exact: true }).fill('admin@example.test');
    await page.getByLabel('Senha', { exact: true }).fill('password');
    await page.getByRole('button', { name: 'Entrar', exact: true }).click();
    await page.waitForURL('**/dashboard');
    await page.goto('/settings/privacy');
    const toggle = page.getByRole('switch');
    await expect(toggle).not.toBeChecked();
    await expect(
        page.getByText('+55 (27) 99999-1234', { exact: true }),
    ).toBeVisible();
    await toggle.check();
    await expect(toggle).toBeEnabled();
    await expect(
        page.getByText('+55 (27) 99999-1234', { exact: true }),
    ).toHaveCount(0);
    await expect(
        page.getByText('+•• (••) •••••-••••', { exact: true }),
    ).toHaveCount(3);
    await page.reload();
    await expect(toggle).toBeChecked();
    await page
        .getByRole('button', {
            name: 'Mostrar números de WhatsApp',
            exact: true,
        })
        .click();
    await expect(toggle).not.toBeChecked();
    await expect(toggle).toBeEnabled();
    await expect(
        page.getByText('+55 (27) 99999-1234', { exact: true }),
    ).toBeVisible();
    await page.reload();
    await expect(toggle).not.toBeChecked();
});
