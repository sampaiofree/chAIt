<script setup lang="ts">
import AuthCard from '@/components/auth/AuthCard.vue';
import AuthInput from '@/components/auth/AuthInput.vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import AppBrand from '@/components/AppBrand.vue';
import AppButton from '@/components/AppButton.vue';

const form = useForm({ password: '', password_confirmation: '' });
</script>

<template>
    <Head title="Crie sua senha" />
    <AuthCard
        title="Crie sua senha definitiva"
        description="Seu acesso foi criado com uma senha temporária. Escolha uma senha diferente para entrar no seu workspace."
    >
        <template #brand><AppBrand /></template>
        <form @submit.prevent="form.post('/primeiro-acesso/senha')">
            <AuthInput
                id="password"
                label="Nova senha"
                v-model="form.password"
                type="password"
                autocomplete="new-password"
                :error="form.errors.password"
                required
            />
            <AuthInput
                id="password-confirmation"
                label="Confirmar nova senha"
                v-model="form.password_confirmation"
                type="password"
                autocomplete="new-password"
                :error="form.errors.password_confirmation"
                required
            />
            <AppButton type="submit" :loading="form.processing"
                >Salvar senha e entrar</AppButton
            >
            <AppButton
                variant="secondary"
                :disabled="form.processing"
                @click="router.post('/logout')"
                >Sair da conta</AppButton
            >
        </form>
    </AuthCard>
</template>
