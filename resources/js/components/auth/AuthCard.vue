<script setup lang="ts">
defineProps<{ title: string; description?: string }>();
</script>

<template>
    <main class="auth-page">
        <section class="auth-card" aria-labelledby="auth-heading">
            <header>
                <slot name="brand" />
                <h1 id="auth-heading">{{ title }}</h1>
                <p v-if="description">{{ description }}</p>
            </header>
            <slot />
        </section>
    </main>
</template>

<style scoped>
.auth-page {
    display: grid;
    place-items: center;
    min-height: 100dvh;
    padding: var(--page-block-padding) var(--page-gutter);
}
.auth-card {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: var(--form-field-gap);
    width: min(100%, 440px);
    min-width: 0;
    padding: var(--card-padding);
    border: 1px solid var(--border);
    border-radius: var(--radius-card);
    background: var(--card);
    overflow-wrap: anywhere;
}
header {
    display: grid;
    justify-items: center;
    gap: var(--form-label-gap);
    margin-bottom: calc(var(--section-gap) - var(--form-field-gap));
    text-align: center;
}
header :deep(.app-brand) {
    margin-bottom: var(--form-label-gap);
    vertical-align: top;
}
h1 {
    font-size: 24px;
    font-weight: 600;
    line-height: 1.25;
    text-wrap: balance;
}
header p,
.auth-card :deep(.auth-prompt) {
    color: var(--text-secondary);
    text-align: center;
}
.auth-card :deep(form) {
    display: grid;
    gap: var(--form-field-gap);
    min-width: 0;
}
.auth-card :deep(label) {
    gap: var(--form-label-gap);
    font-size: 14px;
    font-weight: 500;
}
.auth-card :deep(.form-error) {
    font-size: 14px;
}
.auth-card :deep(.form-checkbox) {
    min-height: var(--control-height);
    cursor: pointer;
    font-weight: 400;
}
.auth-card :deep(input[type='checkbox']) {
    flex: none;
    width: 18px;
    height: 18px;
    accent-color: var(--primary);
    cursor: pointer;
}
.auth-card :deep([data-slot='button']) {
    min-height: var(--control-height);
    height: auto;
    white-space: normal;
}
.auth-card :deep(.form-field + [type='submit']),
.auth-card :deep(.auth-options + [type='submit']) {
    margin-top: calc(var(--form-actions-space) - var(--form-field-gap));
}
.auth-card :deep(a) {
    color: var(--link);
    font-weight: 500;
    text-decoration: underline;
    text-underline-offset: 3px;
}
.auth-card :deep(a:hover) {
    text-decoration-thickness: 2px;
}
.auth-card :deep(.auth-prompt a),
.auth-card :deep(.auth-options a) {
    display: inline-flex;
    align-items: center;
    min-height: var(--control-height);
}
</style>
