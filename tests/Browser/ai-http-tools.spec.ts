import { test, expect } from '@playwright/test';
import type { Page } from '@playwright/test';

async function createAiFlow(page: Page, name: string, includeWait = false, waitSeconds = 86400) {
    await page.goto('/login');
    await page.getByLabel('E-mail', { exact: true }).fill('admin@example.test');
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
    const headers = { 'X-CSRF-TOKEN': csrf || '', Accept: 'application/json' };
    const created = await page.request.post(flowsUrl!, {
        headers,
        data: { name },
    });
    expect(created.ok(), await created.text()).toBeTruthy();
    const flow = (await created.json()).data;
    const endpoint = `${flowsUrl}/${flow.id}`;
    const token = crypto.randomUUID();
    await page.request.post(`${endpoint}/edit-lock`, {
        headers,
        data: { token },
    });
    const graph = flow.graph;
    graph.nodes.push({
        id: 'ai',
        type: 'ai',
        position: { x: 250, y: 180 },
        data: {
            label: 'Conversa de teste',
            ai_prompt: 'Atenda o cliente.',
            ai_model: 'gpt-6.1-sol',
            ai_inactivity_seconds: 3600,
            ai_outputs: [
                {
                    id: 'done',
                    label: 'Atendimento finalizado',
                    instruction: 'Quando concluir.',
                },
                {
                    id: 'human',
                    label: 'Atendimento humano',
                    instruction: 'Quando solicitado.',
                },
            ],
        },
    });

    if (includeWait) {
        graph.nodes.push({
            id: 'wait',
            type: 'wait_reply',
            position: { x: 250, y: 480 },
            data: { label: 'Aguardar Resposta', timeout_seconds: waitSeconds },
        });
    }

    graph.edges.push({
        id: 'enter',
        source: graph.nodes[0].id,
        sourceHandle: 'next',
        target: 'ai',
        targetHandle: 'input',
    });
    const updated = await page.request.put(endpoint, {
        headers: { ...headers, 'X-Flow-Edit-Token': token },
        data: { graph, name: flow.name, revision: flow.revision },
    });
    expect(updated.ok(), await updated.text()).toBeTruthy();
    await page.request.delete(`${endpoint}/edit-lock`, {
        headers,
        data: { token },
    });
    await page.goto(endpoint);
    await expect(page.getByLabel('Nome do fluxo')).toBeEnabled();

    return endpoint;
}


test('HTTP tools can be configured, saved with protected headers, reopened and removed', async ({ page }) => {
    const endpoint = await createAiFlow(page, 'Ferramentas HTTP');
    await page.locator('.vue-flow__node').filter({ hasText: 'Conversa de teste' }).click();
    await page.getByRole('tab', { name: 'Saídas e recursos', exact: true }).click();
    const section = page.locator('[data-issue-field="ai_tools"]');
    await section.getByRole('button', { name: 'Adicionar ferramenta', exact: true }).click();
    await section.getByLabel('Nome', { exact: true }).fill('Realizar matrícula');
    await section.getByLabel('Quando a IA deve usar').fill('Quando o aluno solicitar matrícula.');
    await section.getByLabel('Endpoint HTTPS').fill('https://school.example/api/enrol');
    await section.getByRole('button', { name: 'Adicionar header', exact: true }).click();
    await section.getByLabel('Nome do header').fill('Authorization');
    await section.getByLabel('Valor protegido').fill('Bearer browser-test-secret');
    await section.getByRole('button', { name: 'Adicionar parâmetro', exact: true }).click();
    const parameter = section.locator('.http-parameter');
    await parameter.getByLabel('Nome', { exact: true }).fill('nome');
    await parameter.getByLabel('Dado que a IA deve coletar').fill('Nome completo do aluno');
    await expect.poll(async () => {
        const response = await page.request.get(`${endpoint}/assistant`);
        const { data: state } = await response.json();
        return state.session?.graph.nodes.find((node: { id: string }) => node.id === 'ai')?.data.ai_tools?.[0]?.headers?.[0]?.secret_ref;
    }).toBeTruthy();
    await expect(section.getByLabel('Valor protegido')).toHaveValue('');
    expect(await page.evaluate(() => JSON.stringify(sessionStorage))).not.toContain('browser-test-secret');
    await page.reload();
    await page.locator('.vue-flow__node').filter({ hasText: 'Conversa de teste' }).click();
    await page.getByRole('tab', { name: 'Saídas e recursos', exact: true }).click();
    await expect(section.getByLabel('Nome', { exact: true }).first()).toHaveValue('Realizar matrícula');
    await expect(section.getByLabel('Valor protegido')).toHaveAttribute('placeholder', /preserva/);
    await section.getByRole('button', { name: 'Remover ferramenta', exact: true }).click();
    await expect(section.getByText('Nenhuma ferramenta HTTP configurada.')).toBeVisible();
});
