<?php

namespace App\Services\Flows;

use App\Models\Flow;
use App\Models\FlowVersion;

class FlowVersioning
{
    // Caller holds the workspace and flow locks. Canvas changes are persisted on
    // the flow, but never alter the immutable graph used by an execution.
    public function apply(Flow $flow, array $graph, ?int $userId): FlowVersion
    {
        $validator = app(FlowGraphValidator::class);
        $graph = $validator->validateForPublish($graph, $flow->workspace, $flow);
        $validator->validateResourceReferences($graph, $flow->workspace);
        $current = $flow->publishedVersion;
        if ($current && $this->behavior($validator->normalize($current->graph)) === $this->behavior($graph)) {
            return $current;
        }

        return $flow->versions()->create([
            'workspace_id' => $flow->workspace_id,
            'version' => ((int) $flow->versions()->max('version')) + 1,
            'graph' => $graph,
            'published_by_user_id' => $userId,
            'published_at' => now(),
        ]);
    }

    private function behavior(array $graph): string
    {
        unset($graph['viewport']);
        foreach ($graph['nodes'] as &$node) {
            unset($node['position']);
        }
        unset($node);
        usort($graph['nodes'], fn ($a, $b) => strcmp($a['id'], $b['id']));
        usort($graph['edges'], fn ($a, $b) => strcmp($a['id'], $b['id']));

        return json_encode($this->canonical($graph), JSON_THROW_ON_ERROR);
    }

    private function canonical(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as &$item) {
            if (is_array($item)) {
                $item = $this->canonical($item);
            }
        }

        return $value;
    }
}
