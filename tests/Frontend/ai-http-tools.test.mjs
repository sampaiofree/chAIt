import assert from 'node:assert/strict';
import { test } from 'node:test';
import { newHttpTool, changeHttpParameterSource, acknowledgeHttpHeaders } from '../../resources/js/lib/aiHttpTools.ts';
import { withoutHttpHeaderValues } from '../../resources/js/composables/useFlowAssistant.ts';

test('HTTP parameter origin changes discard properties of the old origin', () => {
    const parameter = { key: 'email', source: 'fixed', field_id: 12, instruction: 'Collect email' };
    changeHttpParameterSource(parameter);
    assert.deepEqual(parameter, { key: 'email', source: 'fixed', value: '' });
    parameter.source = 'field';
    changeHttpParameterSource(parameter);
    assert.deepEqual(parameter, { key: 'email', source: 'field', field_id: null });
});

test('HTTP credential acknowledgement clears passwords and preserves edits made while saving', () => {
    const tool = { ...newHttpTool(), headers: [{ key: 'Authorization', value: 'secret-one' }] };
    const sent = structuredClone([tool]);
    const remote = [{ ...tool, headers: [{ key: 'Authorization', secret_ref: 'protected-reference' }] }];
    acknowledgeHttpHeaders([tool], sent, remote);
    assert.deepEqual(tool.headers, remote[0].headers);
    assert.deepEqual(sent[0].headers, remote[0].headers);
    tool.headers[0].value = 'new-password';
    acknowledgeHttpHeaders([tool], sent, remote);
    assert.equal(tool.headers[0].value, 'new-password');
});

test('HTTP tab recovery never writes plaintext header credentials', () => {
    const input = { graph: { nodes: [{ data: { ai_tools: [{ ...newHttpTool(), headers: [{ key: 'Authorization', value: 'do-not-store', secret_ref: 'ref' }] }] } }] } };
    const recovery = withoutHttpHeaderValues(input);
    assert.equal(JSON.stringify(recovery).includes('do-not-store'), false);
    assert.equal(input.graph.nodes[0].data.ai_tools[0].headers[0].value, 'do-not-store');
    assert.equal(recovery.graph.nodes[0].data.ai_tools[0].headers[0].secret_ref, 'ref');
});
