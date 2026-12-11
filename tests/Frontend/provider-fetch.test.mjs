import assert from 'node:assert/strict';
import test from 'node:test';
import { providerFetch } from '../../resources/js/lib/providerFetch.ts';

test('explicit deferrals retry the same request and keep a stable tracking ID', async (t) => {
    const calls = [];
    const waits = [];
    t.mock.method(globalThis, 'setTimeout', (fn, delay) => { waits.push(delay); fn(); });
    t.mock.method(globalThis, 'fetch', async (input, init) => {
        calls.push({ input, init });
        return calls.length === 1
            ? Response.json({ data: { status: 'deferred', retry_after: 1 } }, { status: 429 })
            : Response.json({ data: { status: 'sent' } });
    });
    const init = { method: 'POST', body: JSON.stringify({ text: 'hello', track_id: 'stable' }) };
    assert.equal((await providerFetch('/send', init)).status, 200);
    assert.equal(calls.length, 2);
    assert.equal(calls[0].init, calls[1].init);
    assert.deepEqual(waits, [1000]);
});

test('deferral retries stop after two attempts', async (t) => {
    let calls = 0;
    t.mock.method(globalThis, 'setTimeout', (fn) => { fn(); });
    t.mock.method(globalThis, 'fetch', async () => {
        calls++;
        return Response.json({ data: { status: 'deferred', retry_after: 1 } }, { status: 429 });
    });
    assert.equal((await providerFetch('/send')).status, 429);
    assert.equal(calls, 3);
});

test('uncertain sends, generic failures and long cooldowns are never replayed', async (t) => {
    for (const [status, data] of [
        [202, { status: 'confirmation_pending' }],
        [500, {}],
        [429, {}],
        [429, { status: 'deferred', retry_after: 60 }],
    ]) {
        let calls = 0;
        t.mock.method(globalThis, 'fetch', async () => {
            calls++;
            return Response.json({ data }, { status });
        });
        assert.equal((await providerFetch('/send')).status, status);
        assert.equal(calls, 1);
    }
});
