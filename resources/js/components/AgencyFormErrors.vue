<script setup lang="ts">
defineProps<{ errors: Record<string, string> }>();
</script>
<template>
    <ul v-if="Object.keys(errors).length" class="form-errors" role="alert">
        <li v-for="(error, field) in errors" :key="field">{{ error }}</li>
    </ul>
</template>
<style scoped>
.form-errors {
    display: grid;
    gap: 6px;
    padding: 12px;
    border-radius: var(--radius);
    color: var(--danger);
    background: var(--danger-soft);
    font-size: 14px;
    overflow-wrap: anywhere;
}
</style>
