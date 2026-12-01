<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import AppBrand from '@/components/AppBrand.vue';
import AppButton from '@/components/AppButton.vue';
import AgencyFormErrors from '@/components/AgencyFormErrors.vue';
import { Input } from '@/components/ui/input';
const form = useForm({ password: '', password_confirmation: '' });
</script>
<template>
    <Head title="Crie sua senha" />
    <main class="initial-password">
        <form @submit.prevent="form.post('/primeiro-acesso/senha')">
            <AppBrand />
            <h1>Crie sua senha definitiva</h1>
            <p>
                Seu acesso foi criado com uma senha temporária. Defina uma nova
                senha para começar a usar seu workspace.
            </p>
            <AgencyFormErrors :errors="form.errors" />
            <label
                >Nova senha<Input
                    v-model="form.password"
                    type="password"
                    autocomplete="new-password"
                    required
            /></label>
            <label
                >Confirmar nova senha<Input
                    v-model="form.password_confirmation"
                    type="password"
                    autocomplete="new-password"
                    required
            /></label>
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
    </main>
</template>
<style scoped>
.initial-password {
    display: grid;
    place-items: center;
    min-height: 100dvh;
    padding: 24px;
}
form {
    display: grid;
    gap: 20px;
    width: min(100%, 440px);
    padding: 28px;
    border: 1px solid var(--border);
    border-radius: 16px;
    background: var(--card);
}
h1 {
    font-size: 24px;
    font-weight: 600;
}
p {
    font-size: 14px;
    color: var(--muted-foreground);
}
label {
    display: grid;
    gap: 8px;
    font-size: 14px;
}
.initial-password :deep(.form-errors) {
    color: var(--danger);
    font-size: 14px;
}
</style>
