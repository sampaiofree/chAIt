export type WebhookOption = {
    value: string;
    label: string;
    detail?: string;
};

function normalize(text: string) {
    return text
        .normalize('NFD')
        .replace(/\p{M}/gu, '')
        .toLocaleLowerCase('pt-BR')
        .replace(/[^\p{L}\p{N}]/gu, '');
}

export function matchesQuery(query: string) {
    const terms = query.trim().split(/\s+/).map(normalize);

    return (text: string) => {
        const normalized = normalize(text);

        return terms.every((term) => normalized.includes(term));
    };
}
