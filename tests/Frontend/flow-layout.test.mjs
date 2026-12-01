import assert from 'node:assert/strict';
import { test } from 'node:test';
import { layoutFlow } from '../../resources/js/lib/flowLayout.ts';

function node(id, height = 120, width = 224) {
    return { id, width, height, isStart: id === 'start' };
}

function assertSeparated(nodes, edges, positions) {
    assert.equal(positions.size, nodes.length);

    for (let index = 0; index < nodes.length; index++) {
        const a = nodes[index];
        const first = positions.get(a.id);
        assert.ok(Number.isFinite(first.x) && Number.isFinite(first.y));

        for (const b of nodes.slice(index + 1)) {
            const second = positions.get(b.id);
            assert.ok(
                first.x + a.width + 80 <= second.x ||
                    second.x + b.width + 80 <= first.x ||
                    first.y + a.height + 100 <= second.y ||
                    second.y + b.height + 100 <= first.y,
                `${a.id} and ${b.id} must have space between them`,
            );
        }
    }

    for (const edge of edges) {
        const source = nodes.find(({ id }) => id === edge.source);
        assert.ok(
            positions.get(edge.target).y >=
                positions.get(edge.source).y + source.height + 100,
        );
    }
}

test('a linear flow uses measured heights and preserves its input', () => {
    const nodes = [node('start'), node('message', 680), node('end', 200)];
    const edges = [
        { source: 'start', target: 'message' },
        { source: 'message', target: 'end' },
    ];
    const before = structuredClone({ nodes, edges });
    const positions = layoutFlow(nodes, edges);
    assertSeparated(nodes, edges, positions);
    assert.deepEqual({ nodes, edges }, before);
    assert.deepEqual(layoutFlow(nodes, edges), positions);
});

test('branches and converging paths stay separate with different node sizes', () => {
    const nodes = [
        node('start'),
        node('menu', 600),
        node('yes', 150, 340),
        node('no', 900),
        node('extra', 200),
        node('merge', 300),
    ];
    const edges = [
        { source: 'start', target: 'menu' },
        { source: 'menu', target: 'yes' },
        { source: 'menu', target: 'no' },
        { source: 'yes', target: 'extra' },
        { source: 'extra', target: 'merge' },
        { source: 'no', target: 'merge' },
    ];
    assertSeparated(nodes, edges, layoutFlow(nodes, edges));
});

test('disconnected groups are placed beside the Start component', () => {
    const nodes = [
        node('loose'),
        node('orphan'),
        node('orphan-child', 700),
        node('start'),
        node('message', 300),
    ];
    const edges = [
        { source: 'start', target: 'message' },
        { source: 'orphan', target: 'orphan-child' },
    ];
    const positions = layoutFlow(nodes, edges);
    assertSeparated(nodes, edges, positions);
    const mainRight = Math.max(
        positions.get('start').x + nodes[3].width,
        positions.get('message').x + nodes[4].width,
    );

    for (const id of ['loose', 'orphan', 'orphan-child']) {
        assert.ok(positions.get(id).x >= mainRight + 160);
    }
});

test('empty and single-node flows are safe', () => {
    assert.deepEqual(layoutFlow([], []), new Map());
    const nodes = [node('start')];
    assertSeparated(nodes, [], layoutFlow(nodes, []));
});

test('invalid connections and cycles fail without changing the graph', () => {
    const nodes = [node('start'), node('message')];
    const cyclic = [
        { source: 'start', target: 'message' },
        { source: 'message', target: 'start' },
    ];
    const before = structuredClone({ nodes, cyclic });
    assert.throws(() => layoutFlow(nodes, cyclic), /ciclo/);
    assert.throws(
        () => layoutFlow(nodes, [{ source: 'start', target: 'missing' }]),
        /inexistentes/,
    );
    assert.throws(
        () => layoutFlow(nodes, [{ source: 'message', target: 'message' }]),
        /ciclo/,
    );
    assert.deepEqual({ nodes, cyclic }, before);
});

test('unmeasured nodes and duplicate IDs are rejected', () => {
    for (const size of [0, -1, NaN, Infinity]) {
        assert.throws(
            () => layoutFlow([node('start', size)], []),
            /carregamento/,
        );
        assert.throws(
            () => layoutFlow([node('start', 120, size)], []),
            /carregamento/,
        );
    }

    assert.throws(
        () => layoutFlow([node('start'), node('start')], []),
        /repetidos/,
    );
});
