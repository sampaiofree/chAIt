<script setup lang="ts">
import AuthCard from '@/components/auth/AuthCard.vue';
import AuthInput from '@/components/auth/AuthInput.vue';
import AppNotice from '@/components/AppNotice.vue';
import AppButton from '@/components/AppButton.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
const props = defineProps<{ token: string; email?: string }>();
const form = useForm({
    token: props.token,
    email: props.email || '',
    password: '',
    password_confirmation: '',
});
const error = computed(
    () =>
        form.errors.email ||
        form.errors.password ||
        form.errors.password_confirmation ||
        form.errors.token,
);
</script>

<template>
    <Head title="Redefinir senha" />
    <AuthCard title="Defina uma nova senha">
        <AppNotice v-if="error" :key="error" variant="error">{{
            error
        }}</AppNotice>
        <form @submit.prevent="form.post('/reset-password')">
            <AuthInput
                id="email"
                label="E-mail"
                v-model="form.email"
                type="email"
                autocomplete="email"
                :error="form.errors.email"
                notified
                required
            />
            <AuthInput
                id="password"
                label="Nova senha"
                v-model="form.password"
                type="password"
                autocomplete="new-password"
                :error="form.errors.password"
                notified
                required
            />
            <AuthInput
                id="password-confirmation"
                label="Confirmar senha"
                v-model="form.password_confirmation"
                type="password"
                autocomplete="new-password"
                :error="form.errors.password_confirmation"
                notified
                required
            />
            <AppButton type="submit" :loading="form.processing">{{
                form.processing ? 'Salvando…' : 'Salvar senha'
            }}</AppButton>
        </form>
    </AuthCard>
</template>
