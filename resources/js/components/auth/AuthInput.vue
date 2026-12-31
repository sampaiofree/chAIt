<script setup lang="ts">
import { Input } from '@/components/ui/input';

defineOptions({ inheritAttrs: false });
defineProps<{
    id: string;
    label: string;
    error?: string;
    notified?: boolean;
}>();
const value = defineModel<string>({ required: true });
</script>

<template>
    <div class="form-field">
        <label :for="id">{{ label }}</label>
        <Input
            v-bind="$attrs"
            :id="id"
            v-model="value"
            :aria-invalid="error ? true : undefined"
            :aria-describedby="error ? `${id}-error` : undefined"
        />
        <p
            v-if="error"
            :id="`${id}-error`"
            class="form-error"
            :role="notified ? undefined : 'alert'"
        >
            {{ error }}
        </p>
    </div>
</template>
