<script setup lang="ts">
import { Trash2 } from '@lucide/vue';
import {
    BaseEdge,
    getBezierPath,
    getSmoothStepPath,
    type EdgeProps,
    type SmoothStepEdgeProps,
} from '@vue-flow/core';
import { computed } from 'vue';

const props = defineProps<{
    edge: SmoothStepEdgeProps & Pick<EdgeProps, 'style' | 'type' | 'curvature'>;
    selected: boolean;
    editable: boolean;
}>();
const emit = defineEmits<{ remove: [] }>();

const geometry = computed(() => {
    const [path, x, y] =
        props.edge.type === 'smoothstep'
            ? getSmoothStepPath(props.edge)
            : getBezierPath(props.edge);

    return { path, x, y };
});
</script>

<template>
    <g class="flow-connection" :class="{ 'is-selected': selected }">
        <BaseEdge
            :id="edge.id"
            :label="edge.label"
            :label-style="edge.labelStyle"
            :label-show-bg="edge.labelShowBg"
            :label-bg-style="edge.labelBgStyle"
            :label-bg-padding="edge.labelBgPadding"
            :label-bg-border-radius="edge.labelBgBorderRadius"
            :marker-start="edge.markerStart"
            :marker-end="edge.markerEnd"
            :interaction-width="edge.interactionWidth"
            :style="edge.style"
            :path="geometry.path"
            :label-x="geometry.x"
            :label-y="geometry.y"
        />
        <foreignObject
            v-if="editable"
            class="flow-connection-action"
            :x="geometry.x - 18"
            :y="geometry.y - 18"
            width="36"
            height="36"
        >
            <button
                type="button"
                class="flow-connection-delete nopan"
                aria-label="Excluir conexão"
                @pointerdown.stop
                @keydown.stop
                @click.stop="emit('remove')"
            >
                <Trash2 :size="16" aria-hidden="true" />
            </button>
        </foreignObject>
    </g>
</template>

<style scoped>
.flow-connection-action {
    visibility: hidden;
    pointer-events: none;
}

.flow-connection-delete {
    display: grid;
    width: 100%;
    height: 100%;
    place-items: center;
    border: 1px solid var(--border);
    border-radius: 50%;
    background: var(--card);
    color: var(--danger);
    cursor: pointer;
    pointer-events: auto;
}

.flow-connection-delete:hover,
.flow-connection-delete:focus-visible {
    background: var(--danger-soft);
    outline: 2px solid var(--danger);
    outline-offset: -2px;
}

.is-selected .flow-connection-action,
.vue-flow__edge:focus .flow-connection-action,
.flow-connection:focus-within .flow-connection-action {
    visibility: visible;
}

.flow-connection:has(.flow-connection-action).is-selected,
.flow-connection:has(.flow-connection-action):focus-within,
.vue-flow__edge:focus .flow-connection:has(.flow-connection-action) {
    --connection-label-offset: -25px;
}

.flow-connection :deep(.vue-flow__edge-textwrapper) {
    translate: 0 var(--connection-label-offset, 0px);
}

@media (hover: hover) {
    .vue-flow__edge:hover .flow-connection-action {
        visibility: visible;
    }

    .vue-flow__edge:hover .flow-connection:has(.flow-connection-action) {
        --connection-label-offset: -25px;
    }
}
</style>
