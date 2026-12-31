import { expect, test } from '@playwright/test';
import type { Page, Route, WebSocketRoute } from '@playwright/test';

// Run with CHAIT_BROWSER_REALTIME=true; the Pusher transport and UAZAPI-facing routes are simulated.
test.skip(
    process.env.CHAIT_BROWSER_REALTIME !== 'true',
    'Requires the isolated realtime browser fixture.',
);

type HistoryOptions = {
    messages?: any[];
    paginated?: boolean;
    secondThread?: boolean;
    media?: (route: Route) => Promise<void>;
};

function historyPage(messages: any[], params: URLSearchParams) {
    const compare = (a: any, b: any) =>
        Date.parse(a.timestamp) - Date.parse(b.timestamp) ||
        a.id.localeCompare(b.id);
    const sorted = [...messages].sort(compare);
    const decode = (cursor: string) =>
        JSON.parse(Buffer.from(cursor, 'base64').toString());
    const encode = (message: any) =>
        Buffer.from(
            JSON.stringify({ id: message.id, timestamp: message.timestamp }),
        ).toString('base64');
    const cursor = params.get('cursor');
    const windowCursor = params.get('window_cursor');
    let rows = cursor
        ? sorted
              .filter((message) => compare(message, decode(cursor)) < 0)
              .slice(-50)
        : sorted.slice(-50);
    let shifted = false;

    if (windowCursor) {
        const interval = sorted.filter(
            (message) => compare(message, decode(windowCursor)) >= 0,
        );

        if (interval.length >= 50) {
            rows = interval.slice(0, 1000);
        }

        shifted = interval.length > 1000;
    }

    const boundary = rows.length ? encode(rows[0]) : null;

    return {
        data: rows,
        window_cursor: boundary,
        window_shifted: shifted,
        next_cursor:
            rows.length &&
            sorted.some((message) => compare(message, rows[0]) < 0)
                ? boundary
                : null,
        read_version: 0,
    };
}

async function setup(
    page: Page,
    holdHistory = false,
    holdConnection = false,
    options: HistoryOptions = {},
) {
    let socket: WebSocketRoute | undefined;
    let channel = '';
    let allowConnection = true;
    let access = { allowed: true, status: 'connected' };
    let workspaceId = 0;
    let historyCalls = 0;
    let readCalls = 0;
    const historyUrls: string[] = [];
    let historyMessages: any[] = options.messages ?? [
        {
            id: 'history-1',
            from_me: false,
            type: 'text',
            text: 'Mensagem do histórico',
            timestamp: '2026-10-16T12:00:00Z',
        },
    ];
    let pausedRead: {
        kind: 'older' | 'refresh';
        started: () => void;
        gate: Promise<void>;
    } | null = null;
    let statusCalls = 0;
    let listCalls = 0;
    let avatarCalls = 0;
    let releaseConnection: () => void = () => {};
    const connectionGate = new Promise<void>((resolve) => {
        releaseConnection = resolve;
    });
    let releaseHistory: () => void = () => {};
    const historyGate = new Promise<void>((resolve) => {
        releaseHistory = resolve;
    });
    const thread = {
        id: 1,
        status: 'in_progress',
        last_message_at: '2026-10-16T12:00:00Z',
        last_message_preview: '<script>literal preview</script>',
        last_message_type: 'text',
        revision: 1,
        unread_count: 0,
        unread_version: 0,
        assigned_to: { id: 1, name: 'Admin de teste' },
        contact: {
            id: 1,
            display_name: 'Contato em tempo real',
            phone: '+5527999999999',
            email: null,
            cpf: null,
            avatar_url: null,
        },
        notes: [],
    };
    await page.route('**/workspaces/*/chat-access*', (route) => {
        workspaceId = Number(
            new URL(route.request().url()).pathname.split('/')[2],
        );

        return route.fulfill({ json: access });
    });
    await page.route('**/broadcasting/auth', (route) =>
        route.fulfill({ json: { auth: 'browser-test-key:fixture-signature' } }),
    );
    await page.routeWebSocket('**/app/**', (ws) => {
        if (!allowConnection) {
            ws.close();

            return;
        }

        socket = ws;
        ws.send(
            JSON.stringify({
                event: 'pusher:connection_established',
                data: JSON.stringify({
                    socket_id: '123.456',
                    activity_timeout: 120,
                }),
            }),
        );
        ws.onMessage((raw) => {
            const message = JSON.parse(String(raw));

            if (message.event === 'pusher:subscribe') {
                channel = message.data.channel;
                ws.send(
                    JSON.stringify({
                        event: 'pusher_internal:subscription_succeeded',
                        channel,
                        data: '{}',
                    }),
                );
            }

            if (message.event === 'pusher:ping') {
                ws.send(JSON.stringify({ event: 'pusher:pong', data: '{}' }));
            }
        });
    });
    await page.route('**/workspaces/*/uazapi/*', async (route) => {
        const path = new URL(route.request().url()).pathname;

        if (path.endsWith('/status')) {
            statusCalls++;
        }

        if (holdConnection && path.endsWith('/connection')) {
            await connectionGate;
        }

        return route.fulfill({
            json: { data: { status: 'connected', phone: '+5527999999999' } },
        });
    });
    await page.route('**/workspaces/*/conversations**', async (route) => {
        const path = new URL(route.request().url()).pathname;

        if (path.endsWith('/messages')) {
            historyCalls++;
            historyUrls.push(route.request().url());

            if (holdHistory) {
                await historyGate;
            }

            const params = new URL(route.request().url()).searchParams;
            const source = path.includes('/conversations/2/')
                ? [
                      {
                          id: 'other-message',
                          text: 'Mensagem da outra conversa',
                          type: 'text',
                          from_me: false,
                          timestamp: '2026-10-16T12:00:00Z',
                      },
                  ]
                : historyMessages;
            const json = options.paginated
                ? historyPage(source, params)
                : { data: source, read_version: 0, next_cursor: null };
            const kind = params.has('cursor') ? 'older' : 'refresh';

            if (pausedRead?.kind === kind) {
                const held = pausedRead;
                pausedRead = null;
                held.started();
                await held.gate;
            }

            await route.fulfill({ json });

            return;
        }

        if (path.endsWith('/read')) {
            readCalls++;

            return route.fulfill({ json: { data: thread } });
        }

        if (path.includes('/media/')) {
            return options.media
                ? options.media(route)
                : route.fulfill({
                      status: 410,
                      json: { data: { url: null, unavailable: true } },
                  });
        }

        if (path.endsWith('/avatar')) {
            avatarCalls++;

            return route.fulfill({
                json: {
                    data: {
                        url: '/fixture-avatar.svg',
                    },
                },
            });
        }

        if (path.endsWith('/contact')) {
            return route.fulfill({ json: { data: thread.contact } });
        }

        listCalls++;

        return route.fulfill({
            json: {
                data: options.secondThread
                    ? [
                          thread,
                          {
                              ...thread,
                              id: 2,
                              contact: {
                                  ...thread.contact,
                                  id: 2,
                                  display_name: 'Outra conversa',
                              },
                          },
                      ]
                    : [thread],
                selected_thread: thread,
                next_cursor: null,
                import: { status: 'complete', complete: true, offset: 1 },
            },
        });
    });
    await page.route(
        '**/workspaces/*/contacts/*/sequence-enrollment',
        (route) =>
            route.fulfill({
                json: {
                    data: null,
                    can_enroll: true,
                    sequences: [{ id: 1, name: 'Sequência de teste' }],
                },
            }),
    );
    await page.route('**/fixture-avatar.svg', (route) =>
        route.fulfill({
            contentType: 'image/svg+xml',
            body: '<svg xmlns="http://www.w3.org/2000/svg" width="32" height="32"><rect width="32" height="32" fill="green"/></svg>',
        }),
    );
    await page.goto('/login');
    await page.getByLabel('E-mail', { exact: true }).fill('admin@example.test');
    await page.getByLabel('Senha', { exact: true }).fill('password');
    await page.getByRole('button', { name: 'Entrar', exact: true }).click();
    await expect(page).toHaveURL(/\/dashboard$/);
    await expect.poll(() => channel).not.toBe('');
    await expect.poll(() => historyCalls).toBe(1);
    function emit(
        type: string,
        data: any,
        threadId = 1,
        eventWorkspaceId = workspaceId,
    ) {
        if (type === 'connection.changed') {
            access = {
                allowed:
                    data.status === 'connected' &&
                    data.provider_available !== false,
                status:
                    data.provider_available === false
                        ? 'unavailable'
                        : data.status,
            };
        }

        socket!.send(
            JSON.stringify({
                event: 'chat.update',
                channel,
                data: JSON.stringify({
                    type,
                    workspace_id: eventWorkspaceId,
                    thread_id: threadId,
                    data,
                }),
            }),
        );
    }
    function publishHistory() {
        releaseHistory();
    }

    return {
        emit,
        setHistory: (messages: any[]) => {
            historyMessages = messages;
        },
        historyUrls,
        holdNextRead: (kind: 'older' | 'refresh') => {
            let release = () => {};
            let started = () => {};
            const gate = new Promise<void>((resolve) => {
                release = resolve;
            });
            const entered = new Promise<void>((resolve) => {
                started = resolve;
            });
            pausedRead = { kind, started, gate };

            return { release, started: entered };
        },
        readCalls: () => readCalls,
        release: publishHistory,
        releaseConnection,
        counts: () => ({ historyCalls, statusCalls, listCalls }),
        avatarCalls: () => avatarCalls,
        thread,
        realtimeUnavailable: () =>
            socket!.send(
                JSON.stringify({
                    event: 'pusher:subscription_error',
                    channel,
                    data: JSON.stringify({
                        type: 'AuthError',
                        error: 'Unavailable',
                        status: 503,
                    }),
                }),
            ),
        realtimeRecovered: () =>
            socket!.send(
                JSON.stringify({
                    event: 'pusher_internal:subscription_succeeded',
                    channel,
                    data: '{}',
                }),
            ),
        disconnect: () => {
            allowConnection = false;
            socket!.close();
        },
    };
}

test('visible contact avatars load without selecting a conversation', async ({
    page,
}) => {
    const state = await setup(page);
    await expect.poll(state.avatarCalls).toBe(1);
    await expect(page.locator('.thread-list .thread img')).toBeVisible();
});

test('the local list renders while connection status is pending', async ({
    page,
}) => {
    const state = await setup(page, false, true);
    await expect(page.getByText('Contato em tempo real').first()).toBeVisible();
    expect(state.counts().listCalls).toBe(1);
    state.releaseConnection();
});

test('an idle chat does not poll and list updates do not reload history', async ({
    page,
}) => {
    const state = await setup(page);
    await expect(
        page.getByText('Mensagem do histórico', { exact: true }),
    ).toBeVisible();
    await expect(
        page.getByText('<script>literal preview</script>', { exact: true }),
    ).toBeVisible();
    await page.clock.install();
    await page.clock.fastForward(65000);
    expect(state.counts()).toEqual({
        historyCalls: 1,
        statusCalls: 0,
        listCalls: 1,
    });
    state.emit('conversation.changed', {
        ...state.thread,
        revision: 2,
        last_message_preview: 'Prévia atualizada',
    });
    await expect(
        page.getByText('Prévia atualizada', { exact: true }),
    ).toBeVisible();
    expect(state.counts().historyCalls).toBe(1);
});

test('a message arriving while history opens survives the snapshot and is shown once', async ({
    page,
}) => {
    const state = await setup(page, true);
    state.emit('message.received', {
        id: 'live-1',
        from_me: false,
        type: 'text',
        text: 'Mensagem durante abertura',
        timestamp: '2026-10-16T12:01:00Z',
    });
    await expect(
        page.getByText('Mensagem durante abertura', { exact: true }),
    ).toBeVisible();
    state.release();
    await expect(
        page.getByText('Mensagem do histórico', { exact: true }),
    ).toBeVisible();
    await expect(
        page.getByText('Mensagem durante abertura', { exact: true }),
    ).toHaveCount(1);
    state.emit('message.received', {
        id: 'live-1',
        track_id: 'same-intent',
        from_me: false,
        type: 'text',
        text: 'Mensagem durante abertura',
        timestamp: '2026-10-16T12:01:00Z',
    });
    await expect(
        page.getByText('Mensagem durante abertura', { exact: true }),
    ).toHaveCount(1);
    expect(state.counts().historyCalls).toBe(1);
});

const realtimeNotice = (page: Page) =>
    page.locator('.app-notification').filter({
        hasText:
            'As atualizações em tempo real serão retomadas automaticamente',
    });
const connectionModal = (page: Page) =>
    page.getByRole('dialog', { name: 'Problema de conexão' });

test('loss of realtime shows an inline notice without reloading history or taking focus', async ({
    page,
}) => {
    const state = await setup(page);
    await expect(
        page.getByText('Mensagem do histórico', { exact: true }),
    ).toBeVisible();
    const search = page.getByRole('textbox', {
        name: 'Buscar por nome ou telefone',
    });
    await search.focus();
    state.realtimeUnavailable();
    await expect(realtimeNotice(page)).toContainText(
        'As atualizações em tempo real serão retomadas automaticamente',
    );
    await expect(connectionModal(page)).toHaveCount(0);
    await expect(search).toBeFocused();
    expect(state.counts().historyCalls).toBe(1);
    state.realtimeRecovered();
    await expect(realtimeNotice(page)).toHaveCount(0);
});

test('connection events preserve local chat and disable sending while disconnected', async ({
    page,
}) => {
    const state = await setup(page);
    state.emit('connection.changed', { status: 'disconnected' });
    await expect(page.locator('.chat-shell')).toBeVisible();
    await expect(
        page.getByText('Mensagem do histórico', { exact: true }),
    ).toBeVisible();
    await expect(page.locator('.connection-setup')).toHaveCount(0);
    state.emit('connection.changed', {
        status: 'connected',
        provider_available: false,
    });
    await expect(page.locator('.chat-shell')).toBeVisible();
    state.emit('connection.changed', {
        status: 'connected',
        provider_available: true,
    });
    await expect(page.locator('.chat-shell')).toBeVisible();
    expect(state.counts().historyCalls).toBe(1);
});

for (const other of [
    'Filtrar conversas',
    'Finalizar atendimento',
    'Adicionar à sequência',
]) {
    test(`realtime notice leaves ${other} usable`, async ({ page }) => {
        const state = await setup(page);

        if (
            other !== 'Filtrar conversas' &&
            (await page
                .getByRole('button', {
                    name: 'Abrir perfil do contato',
                    exact: true,
                })
                .isVisible())
        ) {
            await page
                .getByRole('button', {
                    name: 'Abrir perfil do contato',
                    exact: true,
                })
                .click();
        }

        await page.getByRole('button', { name: other, exact: true }).click();
        const existingDialog = page.getByRole('dialog', {
            name: other,
            exact: true,
        });
        await expect(existingDialog).toBeVisible();
        state.realtimeUnavailable();
        await expect(realtimeNotice(page)).toHaveCount(1);
        await expect(existingDialog).toBeVisible();
        await expect(connectionModal(page)).toHaveCount(0);
        await page.keyboard.press('Escape');
        await expect(existingDialog).toHaveCount(0);
        await expect(realtimeNotice(page)).toBeVisible();
    });
}

test('inline realtime notice fits mobile iPad and desktop', async ({
    page,
}) => {
    const state = await setup(page);
    state.realtimeUnavailable();

    for (const width of [390, 820, 1440]) {
        await page.setViewportSize({ width, height: 844 });
        await expect(realtimeNotice(page)).toBeVisible();
        const box = (await realtimeNotice(page).boundingBox())!;
        expect(box.x).toBeGreaterThanOrEqual(0);
        expect(box.x + box.width).toBeLessThanOrEqual(width);
        expect(
            await page.evaluate(
                () => document.documentElement.scrollWidth <= innerWidth,
            ),
        ).toBe(true);
        await expect(connectionModal(page)).toHaveCount(0);
    }
});

test('initial realtime connection gets ten seconds without a warning', async ({
    page,
}) => {
    const state = await setup(page);
    await page.clock.install();
    await page.clock.fastForward(11000);
    await expect(realtimeNotice(page)).toHaveCount(0);
    state.disconnect();
    await page.reload();
    await expect(
        page.getByRole('textbox', { name: 'Buscar por nome ou telefone' }),
    ).toBeVisible();
    await expect(
        page.getByText('Mensagem do histórico', { exact: true }),
    ).toBeVisible();
    await page.clock.fastForward(9000);
    await expect(realtimeNotice(page)).toHaveCount(0);
    await page.clock.fastForward(1000);
    await expect(realtimeNotice(page)).toContainText(
        'As atualizações em tempo real serão retomadas automaticamente',
    );
    await expect(connectionModal(page)).toHaveCount(0);
});

test('filtered searches page through local conversations without importing chats', async ({
    page,
}) => {
    const state = await setup(page);
    await expect(
        page.getByText('Mensagem do histórico', { exact: true }),
    ).toBeVisible();
    const cursors: string[] = [];
    let imports = 0;
    await page.route('**/workspaces/*/conversations?**', (route) => {
        const cursor = new URL(route.request().url()).searchParams.get(
            'cursor',
        );
        cursors.push(cursor || 'first');

        return route.fulfill({
            json: {
                data: cursor ? [] : [state.thread],
                selected_thread: state.thread,
                next_cursor: cursor ? null : 'second-page',
            },
        });
    });
    await page.route('**/workspaces/*/uazapi/import', (route) => {
        imports++;

        return route.fulfill({ status: 410, json: {} });
    });
    await page.getByPlaceholder('Buscar conversas').fill('Contato');
    await expect(
        page.getByRole('button', { name: 'Carregar mais conversas' }),
    ).toBeEnabled();
    await page.getByRole('button', { name: 'Carregar mais conversas' }).click();
    await expect.poll(() => cursors).toEqual(['first', 'second-page']);
    expect(imports).toBe(0);
});

test('conversation events respect the selected contact tags', async ({
    page,
}) => {
    const state = await setup(page);
    await page.getByRole('button', { name: 'Filtrar conversas' }).click();
    const tag = page
        .getByRole('group', { name: 'Etiquetas' })
        .getByRole('checkbox')
        .first();
    const tagId = Number(await tag.inputValue());
    await tag.check();
    await page.getByRole('button', { name: 'Aplicar filtros' }).click();

    state.emit('conversation.changed', {
        ...state.thread,
        revision: 2,
        tags: [{ id: tagId, name: 'Etiqueta selecionada' }],
    });
    await expect(
        page.getByText('<script>literal preview</script>', { exact: true }),
    ).toBeVisible();

    state.emit('conversation.changed', {
        ...state.thread,
        revision: 3,
        tags: [],
    });
    await expect(
        page.getByText('<script>literal preview</script>', { exact: true }),
    ).toHaveCount(0);
});

test('history stays out of IndexedDB and reload waits for local backend data', async ({
    page,
}) => {
    await page.goto('/login');
    await page.evaluate(async () => {
        await new Promise<void>((resolve, reject) => {
            const request = indexedDB.open('chait-chat-cache', 1);
            request.onupgradeneeded = () =>
                request.result.createObjectStore('entries', { keyPath: 'key' });
            request.onerror = () => reject(request.error);
            request.onsuccess = () => {
                const db = request.result;
                const transaction = db.transaction('entries', 'readwrite');
                transaction.objectStore('entries').put({
                    key: 'legacy:history:1',
                    value: { data: [{ text: 'Legacy private history' }] },
                });
                transaction.oncomplete = () => {
                    db.close();
                    resolve();
                };
            };
        });
    });
    await setup(page);
    await expect(
        page.getByText('Mensagem do histórico', { exact: true }),
    ).toBeVisible();
    expect(
        await page.evaluate(async () =>
            (await indexedDB.databases()).some(
                (db) => db.name === 'chait-chat-cache',
            ),
        ),
    ).toBe(false);
    let release = () => {};
    const gate = new Promise<void>((resolve) => {
        release = resolve;
    });
    await page.route('**/workspaces/*/conversations**', async (route) => {
        await gate;
        await route.fallback();
    });
    await page.reload();
    await expect(
        page.getByText('Mensagem do histórico', { exact: true }),
    ).toHaveCount(0);
    release();
    await expect(
        page.getByText('Mensagem do histórico', { exact: true }),
    ).toBeVisible();
});

test('a history sync reloads local messages once without syncing again or changing unread state and the list', async ({
    page,
}) => {
    const state = await setup(page);
    await expect(
        page.getByText('Mensagem do histórico', { exact: true }),
    ).toBeVisible();
    state.emit('message.received', {
        id: 'history-1',
        from_me: false,
        type: 'text',
        text: 'Texto anterior no buffer ao vivo',
        timestamp: '2026-10-16T12:00:00Z',
    });
    await expect(
        page.getByText('Texto anterior no buffer ao vivo', { exact: true }),
    ).toBeVisible();
    state.emit('conversation.changed', {
        ...state.thread,
        revision: 2,
        unread_count: 1,
        unread_version: 1,
    });
    state.setHistory([
        {
            id: 'history-1',
            from_me: false,
            type: 'text',
            text: 'Texto atualizado pela sincronização',
            timestamp: '2026-10-16T12:00:00Z',
        },
        {
            id: 'synced-2',
            from_me: false,
            type: 'text',
            text: 'Mensagem recuperada',
            timestamp: '2026-10-16T12:01:00Z',
        },
    ]);
    state.emit('history.synced', {});
    await expect(
        page.getByText('Texto atualizado pela sincronização', { exact: true }),
    ).toHaveCount(1);
    await expect(
        page.getByText('Mensagem recuperada', { exact: true }),
    ).toHaveCount(1);
    await expect(
        page.getByText('Texto anterior no buffer ao vivo', { exact: true }),
    ).toHaveCount(0);
    await page.clock.install();
    await page.clock.fastForward(65000);
    expect(state.counts()).toEqual({
        historyCalls: 2,
        statusCalls: 0,
        listCalls: 1,
    });
    expect(new URL(state.historyUrls[1]).search).toBe('');
    expect(state.readCalls()).toBe(0);
});

test('history sync notifications for another conversation or workspace do not reload the open chat', async ({
    page,
}) => {
    const state = await setup(page);
    await expect(
        page.getByText('Mensagem do histórico', { exact: true }),
    ).toBeVisible();
    state.emit('history.synced', {}, 2);
    state.emit('history.synced', {}, 1, -1);
    await page.clock.install();
    await page.clock.fastForward(65000);
    expect(state.counts()).toEqual({
        historyCalls: 1,
        statusCalls: 0,
        listCalls: 1,
    });
    await expect(
        page.getByText('Mensagem do histórico', { exact: true }),
    ).toHaveCount(1);
});

function numberedHistory(count: number, start = 1) {
    return Array.from({ length: count }, (_, index) => {
        const number = start + index;

        return {
            id: 'm-' + String(number).padStart(4, '0'),
            text: 'Mensagem ' + number,
            type: 'text',
            from_me: false,
            timestamp: new Date(Date.UTC(2026, 9, 16, 0, number)).toISOString(),
        };
    });
}
const olderButton = (page: Page) =>
    page.getByRole('button', {
        name: 'Carregar mensagens anteriores',
        exact: true,
    });
async function displayedIds(page: Page) {
    return page
        .locator('[data-message-id]')
        .evaluateAll((rows) =>
            rows.map((row) => (row as HTMLElement).dataset.messageId!),
        );
}

test('an empty conversation receives 100 synced messages and all pages become accessible', async ({
    page,
}) => {
    const state = await setup(page, false, false, {
        messages: [],
        paginated: true,
    });
    await expect(page.locator('.no-messages')).toBeVisible();
    state.setHistory(numberedHistory(100));
    state.emit('history.synced', {});
    await expect(page.locator('.message-row')).toHaveCount(50);
    await olderButton(page).click();
    await expect(page.locator('.message-row')).toHaveCount(100);
    expect(await displayedIds(page)).toEqual(
        numberedHistory(100).map((message) => message.id),
    );
    await expect(olderButton(page)).toHaveCount(0);
    expect(state.counts().historyCalls).toBe(3);
    expect(new URL(state.historyUrls[1]).searchParams.has('sync')).toBe(false);
    expect(state.readCalls()).toBe(0);
});

test('a short exhausted history gains a cursor after syncing older messages', async ({
    page,
}) => {
    const all = numberedHistory(100);
    const state = await setup(page, false, false, {
        messages: all.slice(-10),
        paginated: true,
    });
    await expect(page.locator('.message-row')).toHaveCount(10);
    await expect(olderButton(page)).toHaveCount(0);
    state.setHistory(all);
    state.emit('history.synced', {});
    await expect(page.locator('.message-row')).toHaveCount(50);
    await olderButton(page).click();
    await expect(page.locator('.message-row')).toHaveCount(100);
    expect(await displayedIds(page)).toEqual(all.map((message) => message.id));
    expect(state.counts().historyCalls).toBe(3);
});

test('one interval refresh fills backfills between loaded pages and preserves the reading anchor', async ({
    page,
}) => {
    const all = numberedHistory(200);
    const state = await setup(page, false, false, {
        messages: all,
        paginated: true,
    });
    await expect(page.locator('.message-row')).toHaveCount(50);
    await olderButton(page).click();
    await expect(page.locator('.message-row')).toHaveCount(100);
    await olderButton(page).click();
    await expect(page.locator('.message-row')).toHaveCount(150);
    const anchor = page.locator('[data-message-id="m-0090"]');
    await anchor.scrollIntoViewIfNeeded();
    const top = await anchor.evaluate((row) => row.getBoundingClientRect().top);
    const backfills = [30, 70, 125, 175].map((number) => ({
        ...numberedHistory(1, number)[0],
        id: 'backfill-' + number,
        text: 'Recuperada ' + number,
        timestamp: new Date(Date.UTC(2026, 9, 16, 0, number, 30)).toISOString(),
    }));
    state.setHistory([...all, ...backfills]);
    state.emit('history.synced', {});
    await expect(page.locator('.message-row')).toHaveCount(153);
    expect(state.counts().historyCalls).toBe(4);
    expect(
        new URL(state.historyUrls[3]).searchParams.has('window_cursor'),
    ).toBe(true);
    await expect
        .poll(async () =>
            Math.abs(
                (await anchor.evaluate(
                    (row) => row.getBoundingClientRect().top,
                )) - top,
            ),
        )
        .toBeLessThan(2);

    for (const number of [70, 125, 175]) {
        await expect(
            page.locator('[data-message-id="backfill-' + number + '"]'),
        ).toHaveCount(1);
    }

    await olderButton(page).click();
    await expect(page.locator('.message-row')).toHaveCount(203);
    await olderButton(page).click();
    await expect(page.locator('.message-row')).toHaveCount(204);
    const ids = await displayedIds(page);
    expect(new Set(ids).size).toBe(204);
    expect(ids).toContain('backfill-30');
    await expect(olderButton(page)).toHaveCount(0);
});

test('an exhausted multipage window discovers newly recovered older history', async ({
    page,
}) => {
    const all = numberedHistory(100);
    const state = await setup(page, false, false, {
        messages: all,
        paginated: true,
    });
    await expect(page.locator('.message-row')).toHaveCount(50);
    await olderButton(page).click();
    await expect(page.locator('.message-row')).toHaveCount(100);
    await expect(olderButton(page)).toHaveCount(0);
    state.setHistory([...numberedHistory(10, -9), ...all]);
    state.emit('history.synced', {});
    await expect(olderButton(page)).toBeEnabled();
    expect(state.counts().historyCalls).toBe(3);
    await olderButton(page).click();
    await expect(page.locator('.message-row')).toHaveCount(110);
    expect(new Set(await displayedIds(page)).size).toBe(110);
    await expect(olderButton(page)).toHaveCount(0);
});

test('sync waits for a pending older page and coalesces pending notifications into one refresh', async ({
    page,
}) => {
    const all = numberedHistory(200);
    const state = await setup(page, false, false, {
        messages: all,
        paginated: true,
    });
    await expect(page.locator('.message-row')).toHaveCount(50);
    const held = state.holdNextRead('older');
    await olderButton(page).click();
    await held.started;
    state.setHistory([
        ...all,
        {
            ...all[144],
            id: 'concurrent-backfill',
            text: 'Recuperada durante paginação',
            timestamp: new Date(
                Date.UTC(2026, 9, 16, 0, 145, 30),
            ).toISOString(),
        },
    ]);

    for (let index = 0; index < 10; index++) {
        state.emit('history.synced', {});
    }

    await page
        .getByRole('textbox', { name: 'Buscar por nome ou telefone' })
        .focus();
    expect(state.counts().historyCalls).toBe(2);
    held.release();
    await expect(
        page.getByText('Recuperada durante paginação', { exact: true }),
    ).toHaveCount(1);
    await expect(page.locator('.message-row')).toHaveCount(101);
    expect(state.counts().historyCalls).toBe(3);
    expect(new Set(await displayedIds(page)).size).toBe(101);
});

test('live messages arriving during interval refresh survive the refreshed snapshot', async ({
    page,
}) => {
    const all = numberedHistory(100);
    const state = await setup(page, false, false, {
        messages: all,
        paginated: true,
    });
    await expect(page.locator('.message-row')).toHaveCount(50);
    const held = state.holdNextRead('refresh');
    state.emit('history.synced', {});
    await held.started;
    state.emit('message.received', {
        id: 'during-refresh',
        text: 'Mensagem ao vivo durante atualização',
        type: 'text',
        from_me: false,
        timestamp: '2026-10-17T00:00:00Z',
    });
    await expect(
        page.getByText('Mensagem ao vivo durante atualização', { exact: true }),
    ).toHaveCount(1);
    held.release();
    await expect(page.locator('.message-row')).toHaveCount(51);
    await expect(olderButton(page)).toBeEnabled();
    expect(state.counts().historyCalls).toBe(2);
    await expect(
        page.getByText('Mensagem ao vivo durante atualização', { exact: true }),
    ).toHaveCount(1);
});

for (const kind of ['older', 'refresh'] as const) {
    test(
        'switching conversations ignores a late ' +
            kind +
            ' response and cancels queued refreshes',
        async ({ page }) => {
            const state = await setup(page, false, false, {
                messages: numberedHistory(100),
                paginated: true,
                secondThread: true,
            });
            await expect(page.locator('.message-row')).toHaveCount(50);
            const held = state.holdNextRead(kind);

            if (kind === 'older') {
                await olderButton(page).click();
            } else {
                state.emit('history.synced', {});
            }

            await held.started;
            state.emit('history.synced', {});
            await page
                .locator('.thread-list .thread')
                .filter({ hasText: 'Outra conversa' })
                .click();
            await expect(
                page.getByText('Mensagem da outra conversa', { exact: true }),
            ).toBeVisible();
            held.release();
            await expect(page.locator('.message-row')).toHaveCount(1);
            expect(await displayedIds(page)).toEqual(['other-message']);
            await expect(olderButton(page)).toHaveCount(0);
            expect(state.counts().historyCalls).toBe(3);
        },
    );
}

test('events arriving during a refresh schedule only one follow-up read', async ({
    page,
}) => {
    const all = numberedHistory(100);
    const state = await setup(page, false, false, {
        messages: all,
        paginated: true,
    });
    await expect(page.locator('.message-row')).toHaveCount(50);
    const held = state.holdNextRead('refresh');
    state.emit('history.synced', {});
    await held.started;
    state.setHistory([
        ...all,
        {
            ...all[74],
            id: 'later-backfill',
            text: 'Recuperada após início da consulta',
            timestamp: new Date(Date.UTC(2026, 9, 16, 0, 75, 30)).toISOString(),
        },
    ]);

    for (let index = 0; index < 10; index++) {
        state.emit('history.synced', {});
    }

    state.emit('conversation.changed', {
        ...state.thread,
        revision: 2,
        last_message_preview: 'Lote de eventos entregue',
    });
    await expect(
        page.getByText('Lote de eventos entregue', { exact: true }),
    ).toBeVisible();
    expect(state.counts().historyCalls).toBe(2);
    held.release();
    await expect(
        page.getByText('Recuperada após início da consulta', { exact: true }),
    ).toHaveCount(1);
    await expect(olderButton(page)).toBeEnabled();
    expect(state.counts().historyCalls).toBe(3);
});

test('returning to the same conversation ignores an older page from its previous visit', async ({
    page,
}) => {
    const state = await setup(page, false, false, {
        messages: numberedHistory(100),
        paginated: true,
        secondThread: true,
    });
    await expect(page.locator('.message-row')).toHaveCount(50);
    const held = state.holdNextRead('older');
    await olderButton(page).click();
    await held.started;
    await page
        .locator('.thread-list .thread')
        .filter({ hasText: 'Outra conversa' })
        .click();
    await expect(
        page.getByText('Mensagem da outra conversa', { exact: true }),
    ).toBeVisible();
    await page
        .locator('.thread-list .thread')
        .filter({ hasText: 'Contato em tempo real' })
        .click();
    await expect(page.locator('.message-row')).toHaveCount(50);
    await expect.poll(() => state.counts().historyCalls).toBe(4);
    const received = page.waitForResponse((response) =>
        response.url().includes('/conversations/1/messages?cursor='),
    );
    held.release();
    await received;
    await page.evaluate(
        () =>
            new Promise<void>((resolve) =>
                requestAnimationFrame(() =>
                    requestAnimationFrame(() => resolve()),
                ),
            ),
    );
    expect(await displayedIds(page)).toEqual(
        numberedHistory(100)
            .slice(-50)
            .map((message) => message.id),
    );
    await expect(olderButton(page)).toBeEnabled();
});

test('reopening a cached multipage history reconciles its full interval in one request', async ({
    page,
}) => {
    const all = numberedHistory(100);
    const state = await setup(page, false, false, {
        messages: all,
        paginated: true,
        secondThread: true,
    });
    await expect(page.locator('.message-row')).toHaveCount(50);
    await olderButton(page).click();
    await expect(page.locator('.message-row')).toHaveCount(100);
    state.setHistory(
        all.map((message) =>
            message.id === 'm-0001'
                ? { ...message, text: 'Versão consolidada em cache' }
                : message,
        ),
    );
    state.emit('history.synced', {});
    await expect.poll(() => state.counts().historyCalls).toBe(3);
    await expect(
        page.getByText('Versão consolidada em cache', { exact: true }),
    ).toHaveCount(1);
    await expect(olderButton(page)).toHaveCount(0);
    await page
        .locator('.thread-list .thread')
        .filter({ hasText: 'Outra conversa' })
        .click();
    await expect(
        page.getByText('Mensagem da outra conversa', { exact: true }),
    ).toBeVisible();
    state.setHistory([
        ...all,
        {
            ...all[24],
            id: 'cached-backfill',
            text: 'Recuperada entre páginas em cache',
            timestamp: new Date(Date.UTC(2026, 9, 16, 0, 25, 30)).toISOString(),
        },
    ]);
    await page
        .locator('.thread-list .thread')
        .filter({ hasText: 'Contato em tempo real' })
        .click();
    await expect(
        page.getByText('Recuperada entre páginas em cache', { exact: true }),
    ).toHaveCount(1);
    await expect(page.locator('.message-row')).toHaveCount(101);
    expect(state.counts().historyCalls).toBe(5);
    const reopening = new URL(state.historyUrls[4]).searchParams;
    expect(reopening.has('window_cursor')).toBe(true);
    expect(reopening.get('sync')).toBe('1');
    expect(new Set(await displayedIds(page)).size).toBe(101);
    await expect(olderButton(page)).toHaveCount(0);
});

test('an overflowing refreshed window stays bounded and returning to latest performs one fresh page read', async ({
    page,
}) => {
    const state = await setup(page, false, false, {
        messages: numberedHistory(100),
        paginated: true,
    });
    await expect(page.locator('.message-row')).toHaveCount(50);
    state.setHistory(numberedHistory(1200));
    state.emit('history.synced', {});
    await expect(page.locator('.message-row')).toHaveCount(1000);
    const ids = await displayedIds(page);
    expect(ids[0]).toBe('m-0051');
    expect(ids[999]).toBe('m-1050');
    expect(new Set(ids).size).toBe(1000);
    expect(state.counts().historyCalls).toBe(2);
    await page
        .getByRole('button', { name: 'Novas mensagens', exact: true })
        .click();
    await expect(page.locator('.message-row')).toHaveCount(50);
    await expect(
        page.getByText('Mensagem 1200', { exact: true }),
    ).toBeVisible();
    expect(state.counts().historyCalls).toBe(3);
    expect(new URL(state.historyUrls[2]).search).toBe('');
    expect(await displayedIds(page)).toEqual(
        numberedHistory(1200)
            .slice(-50)
            .map((message) => message.id),
    );
});

test('interval refresh removes stale receipt aliases consolidated by the history job', async ({
    page,
}) => {
    const all = numberedHistory(100).map((message) =>
        message.id === 'm-0075'
            ? { ...message, track_id: 'track-75' }
            : message,
    );
    const receipt = {
        ...all[74],
        id: 'receipt-75',
        whatsapp_id: 'wa-75',
        track_id: null,
        text: 'Confirmação antes da correlação',
    };
    const state = await setup(page, false, false, {
        messages: [...all, receipt],
        paginated: true,
    });
    await expect(page.locator('[data-message-id="receipt-75"]')).toHaveCount(1);
    state.setHistory(
        all.map((message) =>
            message.id === 'm-0075'
                ? { ...message, whatsapp_id: 'wa-75' }
                : message,
        ),
    );
    state.emit('history.synced', {});
    await expect(page.locator('[data-message-id="receipt-75"]')).toHaveCount(0);
    await expect(page.locator('[data-message-id="m-0075"]')).toHaveCount(1);
    await expect(page.locator('.message-row')).toHaveCount(50);
    expect(new Set(await displayedIds(page)).size).toBe(50);
    expect(state.counts().historyCalls).toBe(2);
});

function mediaMessage(id: string, type = 'image') {
    return {
        id,
        type,
        text: id,
        from_me: false,
        is_image: type === 'image',
        media_endpoint: `/workspaces/1/conversations/1/media/${id}`,
        timestamp: '2026-12-10T12:00:00Z',
    };
}

test('images load near the viewport with at most two concurrent requests', async ({
    page,
}) => {
    const calls: string[] = [];
    let active = 0;
    let peak = 0;
    let release!: () => void;
    const gate = new Promise<void>((resolve) => {
        release = resolve;
    });
    await setup(page, false, false, {
        messages: Array.from({ length: 30 }, (_, i) =>
            mediaMessage(`image-${i + 1}`),
        ),
        media: async (route) => {
            calls.push(route.request().url().split('/').pop()!);
            peak = Math.max(peak, ++active);
            await gate;
            active--;
            await route.fulfill({
                json: { data: { url: '/fixture-avatar.svg' } },
            });
        },
    });
    await expect.poll(() => calls.length).toBe(2);
    expect(peak).toBe(2);
    expect(calls).not.toContain('image-15');
    release();
    await expect(page.locator('.image-preview').first()).toBeVisible();
    expect(calls.length).toBeLessThan(10);
    await page.locator('[data-message-id="image-15"]').scrollIntoViewIfNeeded();
    await expect.poll(() => calls.includes('image-15')).toBe(true);
    expect(peak).toBeLessThanOrEqual(2);
});

test('expanded images close with Escape and return focus to the preview', async ({
    page,
}) => {
    await setup(page, false, false, {
        messages: [mediaMessage('preview')],
        media: (route) =>
            route.fulfill({ json: { data: { url: '/fixture-avatar.svg' } } }),
    });
    const preview = page.locator('.image-preview');
    await preview.focus();
    await preview.press('Enter');
    const dialog = page.getByRole('dialog', { name: 'Imagem ampliada' });
    await expect(dialog).toBeVisible();
    await expect(
        dialog.getByRole('button', { name: 'Fechar imagem' }),
    ).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
    await expect(preview).toBeFocused();
});

test('temporary media failures survive history refresh and allow a controlled manual retry', async ({
    page,
}) => {
    let calls = 0;
    const state = await setup(page, false, false, {
        messages: [mediaMessage('retry-image')],
        media: async (route) => {
            calls++;
            await route.fulfill(
                calls === 1
                    ? {
                          status: 503,
                          json: { message: 'Temporary provider failure' },
                      }
                    : { json: { data: { url: '/fixture-avatar.svg' } } },
            );
        },
    });
    const retry = page.getByRole('button', { name: 'Tentar carregar imagem' });
    await expect(retry).toBeVisible();
    state.emit('history.synced', {});
    await expect.poll(() => state.counts().historyCalls).toBe(2);
    expect(calls).toBe(1);
    await page.clock.install();
    await page.clock.fastForward(6000);
    await retry.click();
    await expect(page.locator('.image-preview')).toBeVisible();
    expect(calls).toBe(2);
    await expect(
        page.getByText('Arquivo indisponível.', { exact: true }),
    ).toHaveCount(0);
});

test('confirmed unavailable media is not retried by history refresh', async ({
    page,
}) => {
    let calls = 0;
    const state = await setup(page, false, false, {
        messages: [mediaMessage('expired-image')],
        media: async (route) => {
            calls++;
            await route.fulfill({
                status: 410,
                json: { data: { url: null, unavailable: true } },
            });
        },
    });
    await expect(
        page.getByText('Arquivo indisponível.', { exact: true }),
    ).toBeVisible();
    state.emit('history.synced', {});
    await expect.poll(() => state.counts().historyCalls).toBe(2);
    expect(calls).toBe(1);
});

test('audio and documents remain on demand', async ({ page }) => {
    let calls = 0;
    await setup(page, false, false, {
        messages: [
            mediaMessage('voice', 'ptt'),
            mediaMessage('file', 'document'),
        ],
        media: async (route) => {
            calls++;
            await route.fulfill({
                json: { data: { url: '/fixture-avatar.svg' } },
            });
        },
    });
    await expect(
        page.getByRole('button', { name: 'Carregar áudio' }),
    ).toBeVisible();
    expect(calls).toBe(0);
    await page.getByRole('button', { name: 'Carregar anexo' }).click();
    await expect(page.getByRole('link', { name: 'Ver anexo' })).toBeVisible();
    expect(calls).toBe(1);
    await expect(
        page.getByRole('button', { name: 'Carregar áudio' }),
    ).toBeVisible();
});

test('history sync status distinguishes pending and empty results without a new history request', async ({
    page,
}) => {
    const state = await setup(page, false, false, { messages: [] });
    state.emit('history.sync_status', {
        history_sync_status: 'pending',
        history_limited: false,
    });
    await expect(
        page.getByText('Buscando mensagens recentes…', { exact: true }),
    ).toBeVisible();
    state.emit('history.sync_status', {
        history_sync_status: 'synced',
        history_limited: false,
    });
    await expect(
        page.getByText(
            'Nenhuma mensagem disponível nesta consulta. O histórico anterior pode não estar disponível.',
            { exact: true },
        ),
    ).toBeVisible();
    expect(state.counts().historyCalls).toBe(1);
    state.emit('history.sync_status', {
        history_sync_status: 'failed',
        history_limited: false,
    });
    await expect(
        page.getByRole('button', { name: 'Tentar atualizar', exact: true }),
    ).toBeVisible();
    expect(state.counts().historyCalls).toBe(1);
});

test('limited remote history is separate from locally exhausted pagination', async ({
    page,
}) => {
    const state = await setup(page);
    state.emit('history.sync_status', {
        history_sync_status: 'synced',
        history_limited: true,
    });
    await expect(
        page.getByText(
            'A sincronização recuperou um trecho limitado de mensagens recentes. O histórico anterior pode estar incompleto.',
            { exact: true },
        ),
    ).toBeVisible();
    await expect(olderButton(page)).toHaveCount(0);
    await expect(page.locator('.message-row')).toHaveCount(1);
    expect(state.counts().historyCalls).toBe(1);
});
