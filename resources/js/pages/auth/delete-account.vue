<script setup lang="ts">
import AuthCard from '@/components/auth/AuthCard.vue';
import AuthInput from '@/components/auth/AuthInput.vue';
import AppButton from '@/components/AppButton.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
const email = useForm({ email: '' });
const code = useForm({ code: '' });
const sent = ref(false);
</script>

<template>
    <Head title="Solicitar exclusão de conta" />
    <AuthCard title="Solicitar exclusão de conta">
        <p class="warning">
            Após confirmar o e-mail,
            <strong>seu acesso será bloqueado</strong> e a administração
            analisará seu pedido. Os dados ainda não serão excluídos
            automaticamente.
        </p>
        <form
            @submit.prevent="
                email.post('/exclusao-de-conta', {
                    onSuccess: () => (sent = true),
                })
            "
        >
            <AuthInput
                id="email"
                label="E-mail"
                v-model="email.email"
                type="email"
                autocomplete="email"
                :error="email.errors.email"
                required
            />
            <AppButton
                type="submit"
                :variant="sent ? 'secondary' : 'primary'"
                :loading="email.processing"
                >Enviar código</AppButton
            >
        </form>
        <form
            v-if="sent"
            @submit.prevent="code.post('/exclusao-de-conta/confirmar')"
        >
            <p role="status">
                Se houver uma conta elegível, enviaremos um código de seis
                dígitos para o e-mail informado. Ele expira em 10 minutos.
            </p>
            <AuthInput
                id="code"
                label="Código"
                v-model="code.code"
                inputmode="numeric"
                autocomplete="one-time-code"
                maxlength="6"
                :error="code.errors.code"
                required
            />
            <AppButton type="submit" variant="danger" :loading="code.processing"
                >Confirmar solicitação</AppButton
            >
        </form>
        <p class="auth-prompt"><a href="/login">Voltar ao login</a></p>
    </AuthCard>
</template>

<style scoped>
.warning {
    padding: 12px;
    border-radius: var(--radius);
    background: var(--warning-soft);
    color: var(--foreground);
}
.warning strong {
    color: var(--warning);
}
</style>
