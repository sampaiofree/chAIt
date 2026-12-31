<script setup lang="ts">
import AuthCard from '@/components/auth/AuthCard.vue';
import AuthInput from '@/components/auth/AuthInput.vue';
import AppButton from '@/components/AppButton.vue';
import { Head, useForm } from '@inertiajs/vue3';
const form = useForm({ password: '' });
</script>

<template>
    <Head title="Confirmar senha" />
    <AuthCard
        title="Confirme sua senha"
        description="Para continuar, confirme a senha da sua conta."
    >
        <form @submit.prevent="form.post('/user/confirm-password')">
            <AuthInput
                id="confirm-password"
                label="Senha"
                v-model="form.password"
                type="password"
                autocomplete="current-password"
                :error="form.errors.password"
                required
            />
            <AppButton type="submit" :loading="form.processing"
                >Confirmar</AppButton
            >
        </form>
    </AuthCard>
</template>
