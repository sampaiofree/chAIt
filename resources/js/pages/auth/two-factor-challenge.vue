<script setup lang="ts">
import AuthCard from '@/components/auth/AuthCard.vue';
import AuthInput from '@/components/auth/AuthInput.vue';
import AppButton from '@/components/AppButton.vue';
import { Head, useForm } from '@inertiajs/vue3';
const form = useForm({ code: '', recovery_code: '' });
</script>

<template>
    <Head title="Verificação em duas etapas" />
    <AuthCard
        title="Verificação em duas etapas"
        description="Preencha apenas um dos campos. Use o código do aplicativo de autenticação ou um dos códigos de recuperação que você guardou."
    >
        <form @submit.prevent="form.post('/two-factor-challenge')">
            <AuthInput
                id="code"
                label="Código de autenticação"
                v-model="form.code"
                inputmode="numeric"
                autocomplete="one-time-code"
                :error="form.errors.code"
            />
            <div class="alternative">ou</div>
            <AuthInput
                id="recovery-code"
                label="Código de recuperação"
                v-model="form.recovery_code"
                :error="form.errors.recovery_code"
            />
            <AppButton type="submit" :loading="form.processing">{{
                form.processing ? 'Verificando…' : 'Continuar'
            }}</AppButton>
        </form>
    </AuthCard>
</template>

<style scoped>
.alternative {
    display: flex;
    align-items: center;
    gap: var(--form-button-gap);
    color: var(--text-secondary);
}
.alternative::before,
.alternative::after {
    content: '';
    flex: 1;
    height: 1px;
    background: var(--border);
}
</style>
