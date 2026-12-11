type Entry = { key: string; value: any };
const memory = new Map<string, Entry>();
let generation = 0;

// This database contained only the old chat cache. Other IndexedDB databases are untouched.
function removeLegacyHistory() {
    try {
        indexedDB.deleteDatabase('chait-chat-cache');
    } catch {
        /* IndexedDB can be unavailable in private browsing. */
    }
}
removeLegacyHistory();

export async function cacheGet<T>(key: string): Promise<T | null> {
    const entry = memory.get(key);

    if (!entry) {
        return null;
    }

    memory.delete(key);
    memory.set(key, entry);

    return structuredClone(entry.value) as T;
}

export async function cachePut(key: string, value: any) {
    const epoch = generation;
    const snapshot = JSON.parse(JSON.stringify(value));

    if (epoch !== generation) {
        return;
    }

    memory.delete(key);

    if (key.includes(':history:') && snapshot.data?.length > 100) {
        // An older cursor cannot describe a truncated page without leaving a gap.
        return;
    }

    memory.set(key, { key, value: snapshot });
    const histories = [...memory.keys()].filter((item) =>
        item.includes(':history:'),
    );

    for (const expired of histories.slice(
        0,
        Math.max(0, histories.length - 5),
    )) {
        memory.delete(expired);
    }

    const lists = [...memory.keys()].filter(
        (item) => !item.includes(':history:'),
    );

    for (const expired of lists.slice(0, Math.max(0, lists.length - 10))) {
        memory.delete(expired);
    }
}

export async function clearChatCache() {
    generation++;
    memory.clear();
    removeLegacyHistory();
}

export function forgetChatCache(key: string) {
    memory.delete(key);
}
