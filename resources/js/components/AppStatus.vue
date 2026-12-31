<script setup lang="ts">
defineProps<{ tone?: 'neutral' | 'success' | 'warning' | 'danger' }>();
</script>

<template>
    <span class="app-status" :data-tone="tone"><slot /></span>
</template>

<style scoped>
.app-status {
    display: inline-flex;
    align-items: center;
    justify-self: start;
    gap: 6px;
    padding: 4px 10px;
    border-radius: 999px;
    font-size: 12px;
    line-height: 1.4;
    font-weight: 600;
    color: var(--text-secondary);
    background: var(--muted);
}
[data-tone='success'] {
    color: color-mix(in srgb, var(--success) 85%, var(--foreground));
    background: var(--success-soft);
}
[data-tone='warning'] {
    color: color-mix(in srgb, var(--warning) 85%, var(--foreground));
    background: var(--warning-soft);
}
[data-tone='danger'] {
    color: color-mix(in srgb, var(--danger) 85%, var(--foreground));
    background: var(--danger-soft);
}
</style>
