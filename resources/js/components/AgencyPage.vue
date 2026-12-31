<script setup lang="ts">
defineProps<{ title: string; description?: string }>();
</script>

<template>
    <main class="agency-page">
        <header class="page-header">
            <div>
                <h1>{{ title }}</h1>
                <p v-if="description">{{ description }}</p>
            </div>
            <div class="row-actions"><slot name="actions" /></div>
        </header>
        <slot />
    </main>
</template>

<style scoped>
.agency-page {
    width: 100%;
    min-width: 0;
    padding: var(--page-block-padding) var(--page-gutter) 32px;
    display: grid;
    gap: var(--section-gap);
}
.page-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 16px;
}
h1 {
    font-size: 24px;
    font-weight: 600;
}
p {
    color: var(--muted-foreground);
    font-size: 14px;
    margin-top: 8px;
}
.row-actions,
.agency-page :deep(.row-actions) {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 12px;
}
.agency-page :deep(.panel) {
    background: var(--card);
    border: 1px solid var(--border);
    border-radius: var(--radius-card);
    padding: var(--card-padding);
    min-width: 0;
}
.agency-page :deep(.panel h2) {
    font-size: 18px;
    font-weight: 600;
    margin-bottom: 8px;
}
.agency-page :deep(.panel p) {
    color: var(--muted-foreground);
    font-size: 14px;
    margin-bottom: 16px;
}
.agency-page :deep(.form-fields) {
    display: grid;
    gap: 16px;
    border: 0;
    padding: 0;
    min-width: 0;
}
.agency-page :deep(.form-field) {
    display: grid;
    gap: 6px;
    min-width: 0;
    font-size: 14px;
}
.agency-page :deep(.form-field small) {
    color: var(--muted-foreground);
}
.agency-page :deep(.record) {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 16px;
    padding: 18px 0;
    border-top: 1px solid var(--border);
}
.agency-page :deep(.record:first-child) {
    border-top: 0;
}
.agency-page :deep(.record-info) {
    min-width: 0;
    display: grid;
    gap: 4px;
    overflow-wrap: anywhere;
}
.agency-page :deep(.record-info span:not(.app-status)) {
    color: var(--muted-foreground);
    font-size: 14px;
}
.agency-page :deep(.pagination) {
    display: flex;
    justify-content: space-between;
    gap: 16px;
    padding-top: 16px;
    font-size: 14px;
}
.agency-page :deep(a) {
    color: var(--link);
    text-decoration: underline;
    text-underline-offset: 3px;
}
.agency-page :deep(.record > a),
.agency-page :deep(.pagination a) {
    display: inline-flex;
    align-items: center;
    min-height: var(--control-height);
    font-weight: 500;
}
.agency-page :deep(select) {
    width: 100%;
    min-width: 0;
    min-height: var(--control-height);
    border: 1px solid var(--input);
    border-radius: var(--radius);
    padding: 8px;
    background: var(--background);
    color: var(--foreground);
}
.agency-page :deep(.preview) {
    max-width: 180px;
    max-height: 80px;
    object-fit: contain;
}
.agency-page :deep(input[type='file']) {
    width: 100%;
    min-width: 0;
    padding: 8px;
    border: 1px solid var(--input);
    border-radius: var(--radius);
    font-size: 13px;
}
.agency-page :deep(input[type='file']::file-selector-button) {
    margin-right: 12px;
    padding: 6px 10px;
    border: 0;
    border-radius: 6px;
    background: var(--card);
    color: var(--foreground);
}
</style>
