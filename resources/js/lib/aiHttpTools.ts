export type AiHttpParameter = {
    key: string;
    source: 'ai' | 'field' | 'fixed';
    instruction?: string;
    field_id?: number | null;
    value?: string;
};
export type AiHttpTool = {
    id: string;
    name: string;
    instruction: string;
    method: 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE';
    url: string;
    headers: { key: string; secret_ref?: string; value?: string }[];
    parameters: AiHttpParameter[];
};
export function newHttpTool(): AiHttpTool {
    return {
        id: crypto.randomUUID(),
        name: '',
        instruction: '',
        method: 'POST',
        url: '',
        headers: [],
        parameters: [],
    };
}
export function changeHttpParameterSource(parameter: AiHttpParameter) {
    delete parameter.instruction;
    delete parameter.field_id;
    delete parameter.value;

    if (parameter.source === 'ai') {
        parameter.instruction = '';
    }

    if (parameter.source === 'field') {
        parameter.field_id = null;
    }

    if (parameter.source === 'fixed') {
        parameter.value = '';
    }
}

export function acknowledgeHttpHeaders(
    current: AiHttpTool[],
    sent: AiHttpTool[],
    remote: AiHttpTool[],
) {
    for (const tool of current) {
        const sentTool = sent.find((item) => item.id === tool.id);
        const remoteTool = remote.find((item) => item.id === tool.id);

        for (const header of tool.headers) {
            const previous = sentTool?.headers.find(
                (item) => item.key === header.key,
            );
            const saved = remoteTool?.headers.find(
                (item) => item.key === header.key,
            );

            if (
                previous &&
                saved?.secret_ref &&
                previous.value === header.value
            ) {
                delete header.value;
                header.secret_ref = saved.secret_ref;
                // Update the acknowledged snapshot while preserving keystrokes made in flight.
                delete previous.value;
                previous.secret_ref = saved.secret_ref;
            }
        }
    }
}
