import assert from 'node:assert/strict';
import test from 'node:test';

let deleted = 0;
globalThis.indexedDB = { deleteDatabase(name) {
 assert.equal(name, 'chait-chat-cache'); deleted++; 
} };
const { cacheGet, cachePut, clearChatCache } = await import('../../resources/js/lib/chatCache.ts');

test('removes the legacy database and keeps only five recent histories in memory', async () => {
    await clearChatCache();

    for (let i = 0; i < 6; i++) {
await cachePut(`user:workspace:history:${i}`, { data: [{ id: `${i}` }] });
}

    assert.equal(await cacheGet('user:workspace:history:0'), null);
    assert.equal((await cacheGet('user:workspace:history:5')).data[0].id, '5');
    assert.ok(deleted > 0);
});

test('does not keep a truncated page with a cursor that skips messages', async () => {
    await cachePut('history:unused', {});
    await cachePut('user:workspace:history:1', { data: Array.from({ length: 101 }, (_, id) => ({ id })), next_cursor: 'after-101' });
    assert.equal(await cacheGet('user:workspace:history:1'), null);
});

test('clears all snapshots on permission, workspace and session changes', async () => {
    await cachePut('user:workspace:history:1', { data: [{ id: 'private' }] });
    const snapshot = await cacheGet('user:workspace:history:1');
    snapshot.data[0].id = 'mutated';
    assert.equal((await cacheGet('user:workspace:history:1')).data[0].id, 'private');
    await clearChatCache();
    assert.equal(await cacheGet('user:workspace:history:1'), null);
});
