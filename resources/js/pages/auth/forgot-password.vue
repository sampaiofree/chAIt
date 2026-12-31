<script setup lang="ts">
import AuthCard from '@/components/auth/AuthCard.vue';
import AuthInput from '@/components/auth/AuthInput.vue';
import AppNotice from '@/components/AppNotice.vue';
import AppButton from '@/components/AppButton.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
defineProps<{ status?: string }>();
const form = useForm({ email: '' });
</script>

<template>
    <Head title="Recuperar senha" />
    <AuthCard
        title="Recuperar senha"
        description="Informe o e-mail da sua conta para receber um link de redefinição de senha."
    >
        <AppNotice v-if="status" :key="status" variant="success">{{
            status
        }}</AppNotice>
        <AppNotice
            v-if="form.errors.email"
            :key="form.errors.email"
            variant="error"
            >{{ form.errors.email }}</AppNotice
        >
        <form @submit.prevent="form.post('/forgot-password')">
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
            <AppButton type="submit" :loading="form.processing">{{
                form.processing ? 'Enviando…' : 'Enviar instruções'
            }}</AppButton>
        </form>
        <p class="auth-prompt"><Link href="/login">Voltar ao login</Link></p>
    </AuthCard>
</template>
