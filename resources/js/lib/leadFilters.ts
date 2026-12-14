export type LeadCriterion = {
    field: string;
    operator: string;
    value: string;
    field_id?: number | null;
};
export type LeadFilters = {
    version?: number;
    search?: string;
    tag_ids?: number[];
    tag_mode?: string;
    untagged?: boolean;
    attendance?: 'all' | 'open' | 'not_open';
    window_24h?: 'all' | 'active' | 'inactive';
    from?: string;
    to?: string;
    combine?: string;
    criteria?: LeadCriterion[];
    order?: string;
};
export type LeadFilterCatalog = {
    tags: { id: number; name: string; color?: string }[];
    fields: { id: number; name: string }[];
};
export function emptyLeadFilters(): LeadFilters {
    return {
        version: 1,
        search: '',
        tag_ids: [],
        tag_mode: 'or',
        untagged: false,
        attendance: 'all',
        window_24h: 'all',
        from: '',
        to: '',
        combine: 'and',
        criteria: [],
    };
}
