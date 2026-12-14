<script setup lang="ts">
import { usePrivacy } from '@/composables/usePrivacy';
defineProps<{ value?: string | null; fallback?: string }>();
const { phone } = usePrivacy();
</script>
<template>
    <span>{{ phone(value, fallback) }}</span>
</template>
