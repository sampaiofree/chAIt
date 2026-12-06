import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';

async function fixture(page: Page) {
    await page.goto('/login');
    await page.getByLabel('E-mail', { exact: true }).fill('admin@example.test');
    await page.getByLabel('Senha', { exact: true }).fill('password');
    await page.getByRole('button', { name: 'Entrar', exact: true }).click();
    await expect(page).toHaveURL(/\/dashboard$/);
    const flowsUrl = (await page
        .getByRole('link', { name: 'Fluxos', exact: true })
        .getAttribute('href'))!;
    await page.goto(flowsUrl);
    const csrf = await page
        .locator('meta[name="csrf-token"]')
        .getAttribute('content');
    const token = crypto.randomUUID();
    const headers = {
        'X-CSRF-TOKEN': csrf || '',
        Accept: 'application/json',
        'X-Flow-Edit-Token': token,
    };
    const created = await page.request.post(flowsUrl, {
        headers,
        data: { name: 'Mídia e ordem' },
    });
    expect(created.status()).toBe(201);
    const flow = (await created.json()).data;
    const endpoint = `${flowsUrl}/${flow.id}`;
    expect(
        (
            await page.request.post(`${endpoint}/edit-lock`, {
                headers,
                data: { token },
            })
        ).ok(),
    ).toBeTruthy();
    const upload = await page.request.post(`${endpoint}/assets`, {
        headers,
        multipart: {
            file: {
                name: 'imagem.png',
                mimeType: 'image/png',
                buffer: Buffer.from(
                    'iVBORw0KGgoAAAANSUhEUgAAAFAAAAAoAQMAAABTru9CAAAAIGNIUk0AAHomAACAhAAA+gAAAIDoAAB1MAAA6mAAADqYAAAXcJy6UTwAAAAGUExURU9G5f///23FO4cAAAABYktHRAH/Ai3eAAAADklEQVQY02NgGAVDEQAAAbgAAd1SWY8AAAAASUVORK5CYII=',
                    'base64',
                ),
            },
        },
    });
    expect(upload.status()).toBe(201);
    const asset = (await upload.json()).data;
    const items = [
        {
            id: 'text',
            kind: 'text',
            text: {
                template_version: 1,
                parts: [
                    { type: 'text', text: 'Olá, ' },
                    { type: 'standard', key: 'primeiro_nome' },
                    { type: 'text', text: ', veja os arquivos.' },
                ],
            },
        },
        { id: 'delay', kind: 'delay', seconds: 3 },
        {
            id: 'image',
            kind: 'media',
            media_type: 'image',
            asset_id: asset.id,
            original_name: asset.original_name,
            caption: 'Legenda preservada',
        },
        {
            id: 'video',
            kind: 'media',
            media_type: 'video',
            original_name: 'video.mp4',
        },
        {
            id: 'document',
            kind: 'media',
            media_type: 'document',
            original_name: 'documento.pdf',
        },
        {
            id: 'audio',
            kind: 'media',
            media_type: 'audio',
            original_name: 'audio.mp3',
        },
        {
            id: 'button',
            kind: 'button',
            text: 'Saiba mais',
            button: { kind: 'url', label: 'Abrir', url: 'https://example.com' },
        },
    ];
    const graph = {
        schema_version: 2,
        nodes: [
            {
                id: 'start',
                type: 'start',
                position: { x: 400, y: 20 },
                data: { label: 'Início' },
            },
            {
                id: 'content',
                type: 'content',
                position: { x: 400, y: 180 },
                data: { label: 'Conteúdo de mídia', items },
            },
            {
                id: 'next',
                type: 'content',
                position: { x: 400, y: 400 },
                data: {
                    label: 'Próximo bloco',
                    items: [{ id: 'end', kind: 'text', text: 'Fim' }],
                },
            },
        ],
        edges: [
            {
                id: 'begin',
                source: 'start',
                sourceHandle: 'next',
                target: 'content',
                targetHandle: 'input',
            },
            {
                id: 'end',
                source: 'content',
                sourceHandle: 'next',
                target: 'next',
                targetHandle: 'input',
            },
        ],
        viewport: { x: 0, y: 0, zoom: 1 },
    };
    expect(
        (
            await page.request.put(endpoint, {
                headers,
                data: { graph, name: flow.name, revision: 1 },
            })
        ).ok(),
    ).toBeTruthy();
    await page.request.delete(`${endpoint}/edit-lock`, {
        headers,
        data: { token },
    });
    await page.goto(endpoint);
    await expect(page.getByLabel('Nome do fluxo')).toBeEnabled();
    const card = page.locator('.vue-flow__node[data-id="content"]');
    await page
        .getByRole('button', { name: 'Ajustar visualização', exact: true })
        .click();
    await card.locator('.node-header').click();
    const panel = page.locator('.content-items');
    await expect(panel).toBeVisible();
    const readItems = async () => {
        const response = await page.request.get(`${endpoint}/assistant`);
        const state = (await response.json()).data;

        return state.flow.graph.nodes.find(
            (node: { id: string }) => node.id === 'content',
        ).data.items;
    };
    const order = async () =>
        (await readItems()).map((item: { id: string }) => item.id);

    return { endpoint, card, panel, items, order, readItems };
}

async function dragBefore(
    page: Page,
    sourceId: string,
    targetId: string,
    cancel = false,
) {
    const source = page.locator(
        `[data-content-item-id="${sourceId}"] .content-drag-handle`,
    );
    await source.scrollIntoViewIfNeeded();
    const start = (await source.boundingBox())!;
    await page.mouse.move(
        start.x + start.width / 2,
        start.y + start.height / 2,
    );
    await page.mouse.down();
    const target = page.locator(`[data-content-item-id="${targetId}"]`);
    await target.scrollIntoViewIfNeeded();
    const end = (await target.boundingBox())!;
    await page.mouse.move(end.x + 30, end.y + 10, { steps: 8 });
    await expect(target).toHaveClass(/message-item--drop-before/);

    if (cancel) {
        await page.keyboard.press('Escape');
    }

    await page.mouse.up();
}

test('cards and editor show image previews and media icons for every item including those beyond the first two', async ({
    page,
}) => {
    const f = await fixture(page);
    await expect(f.card.locator('.preview-item')).toHaveCount(7);
    await expect(f.card.getByText('Abrir', { exact: true })).toHaveCount(1);

    for (const root of [f.card, f.panel]) {
        const image = root.locator(
            '.flow-media-preview[data-media-type="image"] img',
        );
        await image.scrollIntoViewIfNeeded();
        await expect
            .poll(() =>
                image.evaluate(
                    (element: HTMLImageElement) => element.naturalWidth,
                ),
            )
            .toBeGreaterThan(0);

        for (const type of ['video', 'document', 'audio']) {
            await expect(
                root.locator(
                    `.flow-media-preview[data-media-type="${type}"] svg`,
                ),
            ).toHaveCount(1);
            await expect(
                root.locator(
                    `.flow-media-preview[data-media-type="${type}"] img`,
                ),
            ).toHaveCount(0);
        }
    }

    await page.route('**/assets/*/preview', (route) =>
        route.fulfill({ status: 404 }),
    );
    await page.reload();
    await f.card.locator('.node-header').click();
    const preview = f.panel.locator('[data-media-type="image"]');
    await preview.scrollIntoViewIfNeeded();
    await expect(preview).toContainText('Arquivo indisponível');
    await expect(preview.locator('svg')).toHaveCount(1);
});

test('dragging and arrows preserve content and IDs after autosave and reload; Escape cancels a drag', async ({
    page,
}) => {
    const f = await fixture(page);
    const firstHandle = f.panel.locator('.content-drag-handle').first();
    await firstHandle.click();
    expect(await f.order()).toEqual(f.items.map((item) => item.id));
    const panel = page.locator('.settings-panel');
    const scrollBefore = await panel.evaluate((element) => element.scrollTop);
    const start = (await firstHandle.boundingBox())!;
    const bounds = (await panel.boundingBox())!;
    await page.mouse.move(start.x + 10, start.y + 10);
    await page.mouse.down();
    await page.mouse.move(bounds.x + 40, bounds.y + bounds.height - 15, {
        steps: 5,
    });
    await expect
        .poll(() => panel.evaluate((element) => element.scrollTop))
        .toBeGreaterThan(scrollBefore + 30);
    await page.keyboard.press('Escape');
    await page.mouse.up();
    expect(await f.order()).toEqual(f.items.map((item) => item.id));
    await dragBefore(page, 'image', 'text');
    const reordered = [
        'image',
        'text',
        'delay',
        'video',
        'document',
        'audio',
        'button',
    ];
    await expect.poll(f.order).toEqual(reordered);
    expect((await f.readItems())[0]).toEqual(f.items[2]);
    await dragBefore(page, 'text', 'image', true);
    await expect(f.panel.locator('.message-item--dragging')).toHaveCount(0);
    expect(await f.order()).toEqual(reordered);
    await f.panel
        .locator('[data-content-item-id="image"]')
        .getByRole('button', { name: 'Mover para baixo', exact: true })
        .click();
    await expect
        .poll(f.order)
        .toEqual([
            'text',
            'image',
            'delay',
            'video',
            'document',
            'audio',
            'button',
        ]);
    await page.reload();
    await f.card.locator('.node-header').click();
    await expect(f.panel.locator('.message-item').nth(1)).toHaveAttribute(
        'data-content-item-id',
        'image',
    );
    await expect(
        f.panel
            .locator('[data-content-item-id="image"]')
            .getByLabel('Legenda', { exact: true }),
    ).toHaveText('Legenda preservada');
    expect(await f.readItems()).toEqual([
        f.items[0],
        f.items[2],
        f.items[1],
        ...f.items.slice(3),
    ]);
});

test('tall cards are measured by auto-organize and read-only tabs cannot reorder', async ({
    page,
    context,
}) => {
    const f = await fixture(page);
    await page
        .getByRole('button', { name: 'Auto-organizar', exact: true })
        .click();
    await expect
        .poll(async () => {
            const content = (await f.card.boundingBox())!;
            const next = (await page
                .locator('.vue-flow__node[data-id="next"]')
                .boundingBox())!;

            return next.y - (content.y + content.height);
        })
        .toBeGreaterThan(0);
    const other = await context.newPage();
    await other.goto(f.endpoint);
    await expect(other.getByLabel('Nome do fluxo')).toBeDisabled();
    await other
        .locator('.vue-flow__node[data-id="content"] .node-header')
        .click();
    await expect(other.locator('.content-drag-handle').first()).toBeDisabled();
    await other.close();
});

test('touch handles reorder on mobile without turning a cancelled gesture into an edit', async ({
    browser,
}) => {
    const context = await browser.newContext({
        viewport: { width: 390, height: 844 },
        hasTouch: true,
        isMobile: true,
    });
    const page = await context.newPage();
    const f = await fixture(page);
    const handle = f.panel.locator(
        '[data-content-item-id="delay"] .content-drag-handle',
    );
    await handle.scrollIntoViewIfNeeded();
    const start = (await handle.boundingBox())!;
    const target = f.panel.locator('[data-content-item-id="text"]');
    const end = (await target.boundingBox())!;
    const client = await context.newCDPSession(page);
    const x = start.x + start.width / 2;
    const y = start.y + start.height / 2;
    await client.send('Input.dispatchTouchEvent', {
        type: 'touchStart',
        touchPoints: [{ x, y }],
    });
    await client.send('Input.dispatchTouchEvent', {
        type: 'touchMove',
        touchPoints: [{ x: end.x + 30, y: Math.max(end.y + 10, 170) }],
    });
    await client.send('Input.dispatchTouchEvent', {
        type: 'touchCancel',
        touchPoints: [],
    });
    await expect(f.panel.locator('.message-item--dragging')).toHaveCount(0);
    expect(await f.order()).toEqual(f.items.map((item) => item.id));
    await client.send('Input.dispatchTouchEvent', {
        type: 'touchStart',
        touchPoints: [{ x, y }],
    });
    await client.send('Input.dispatchTouchEvent', {
        type: 'touchMove',
        touchPoints: [{ x: end.x + 30, y: Math.max(end.y + 10, 170) }],
    });
    await client.send('Input.dispatchTouchEvent', {
        type: 'touchEnd',
        touchPoints: [],
    });
    await expect
        .poll(f.order)
        .toEqual([
            'delay',
            'text',
            'image',
            'video',
            'document',
            'audio',
            'button',
        ]);
    await context.close();
});

test('media previews and reorder controls fit desktop and mobile in both themes', async ({
    page,
}, testInfo) => {
    const f = await fixture(page);

    for (const width of [1440, 390]) {
        await page.setViewportSize({ width, height: 900 });

        for (const theme of ['light', 'dark']) {
            await page.evaluate(
                (dark) =>
                    document.documentElement.classList.toggle('dark', dark),
                theme === 'dark',
            );
            const image = f.panel.locator('[data-content-item-id="image"]');
            await image.scrollIntoViewIfNeeded();
            await expect(image.locator('img')).toBeVisible();
            expect(
                await page.evaluate(
                    () =>
                        document.documentElement.scrollWidth <=
                        window.innerWidth,
                ),
            ).toBeTruthy();
            const panelBounds = (await page
                .locator('.settings-panel')
                .boundingBox())!;
            const controls = await image.locator('.item-heading').boundingBox();
            expect(controls!.x).toBeGreaterThanOrEqual(panelBounds.x);
            expect(controls!.x + controls!.width).toBeLessThanOrEqual(
                panelBounds.x + panelBounds.width,
            );
            await page.screenshot({
                path: testInfo.outputPath(
                    `content-media-${width}-${theme}.png`,
                ),
            });
        }
    }
});
