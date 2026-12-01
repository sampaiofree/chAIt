export type FlowLayoutNode = {
    id: string;
    width: number;
    height: number;
    isStart?: boolean;
};

type FlowLayoutEdge = { source: string; target: string };
type Position = { x: number; y: number };

const horizontalGap = 80;
const verticalGap = 100;
const componentGap = 160;
const margin = 80;

/** Arrange a DAG using measured node sizes, without changing the input graph. */
export function layoutFlow(
    nodes: readonly FlowLayoutNode[],
    edges: readonly FlowLayoutEdge[],
): Map<string, Position> {
    const byId = new Map(nodes.map((node) => [node.id, node]));

    if (byId.size !== nodes.length) {
        throw new Error(
            'Não foi possível organizar: há blocos com IDs repetidos.',
        );
    }

    for (const node of nodes) {
        if (
            !Number.isFinite(node.width) ||
            !Number.isFinite(node.height) ||
            node.width <= 0 ||
            node.height <= 0
        ) {
            throw new Error(
                'Aguarde o carregamento dos blocos para organizar o fluxo.',
            );
        }
    }

    const outgoing = new Map(nodes.map(({ id }) => [id, [] as string[]]));
    const neighbors = new Map(nodes.map(({ id }) => [id, [] as string[]]));
    const incomingCount = new Map(nodes.map(({ id }) => [id, 0]));
    const levels = new Map(nodes.map(({ id }) => [id, 0]));

    for (const edge of edges) {
        if (!byId.has(edge.source) || !byId.has(edge.target)) {
            throw new Error(
                'Não foi possível organizar: há conexões com blocos inexistentes.',
            );
        }

        outgoing.get(edge.source)!.push(edge.target);
        neighbors.get(edge.source)!.push(edge.target);
        neighbors.get(edge.target)!.push(edge.source);
        incomingCount.set(edge.target, incomingCount.get(edge.target)! + 1);
    }

    // Longest-path levels keep every destination below all of its predecessors.
    const ordered = nodes
        .filter(({ id }) => incomingCount.get(id) === 0)
        .map(({ id }) => id);

    for (let index = 0; index < ordered.length; index++) {
        const id = ordered[index];

        for (const target of outgoing.get(id)!) {
            levels.set(
                target,
                Math.max(levels.get(target)!, levels.get(id)! + 1),
            );
            const count = incomingCount.get(target)! - 1;
            incomingCount.set(target, count);

            if (count === 0) {
                ordered.push(target);
            }
        }
    }

    if (ordered.length !== nodes.length) {
        throw new Error(
            'Não foi possível organizar: as conexões formam um ciclo.',
        );
    }

    // Lay out the component containing Start first, then disconnected groups.
    const seeds = [...nodes.filter((node) => node.isStart), ...nodes];
    const visited = new Set<string>();
    const positions = new Map<string, Position>();
    let componentX = margin;

    for (const seed of seeds) {
        if (visited.has(seed.id)) {
            continue;
        }

        const component = new Set([seed.id]);
        const queue = [seed.id];
        visited.add(seed.id);

        for (let index = 0; index < queue.length; index++) {
            for (const neighbor of neighbors.get(queue[index])!) {
                if (!visited.has(neighbor)) {
                    visited.add(neighbor);
                    component.add(neighbor);
                    queue.push(neighbor);
                }
            }
        }

        const rows: FlowLayoutNode[][] = [];

        for (const id of ordered) {
            if (component.has(id)) {
                (rows[levels.get(id)!] ??= []).push(byId.get(id)!);
            }
        }

        const rowWidths = rows.map(
            (row) =>
                row.reduce((width, node) => width + node.width, 0) +
                (row.length - 1) * horizontalGap,
        );
        const componentWidth = Math.max(...rowWidths);
        let y = margin;

        rows.forEach((row, index) => {
            let x = componentX + (componentWidth - rowWidths[index]) / 2;
            let rowHeight = 0;

            for (const node of row) {
                positions.set(node.id, { x, y });
                x += node.width + horizontalGap;
                rowHeight = Math.max(rowHeight, node.height);
            }

            y += rowHeight + verticalGap;
        });

        componentX += componentWidth + componentGap;
    }

    return positions;
}
