<script setup lang="ts">
import AuthCard from '@/components/auth/AuthCard.vue';
import AuthInput from '@/components/auth/AuthInput.vue';
import AppNotice from '@/components/AppNotice.vue';
import AppBrand from '@/components/AppBrand.vue';
import AppButton from '@/components/AppButton.vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
defineProps<{
    canResetPassword?: boolean;
    canRegister?: boolean;
    status?: string;
    errors?: Record<string, string>;
}>();
const form = useForm({ email: '', password: '', remember: false });
const page = usePage<any>();
const submit = () => form.post('/login');
const error = computed(() => form.errors.email || form.errors.password);
</script>

<template>
    <Head title="Entrar" />
    <AuthCard
        title="Bem-vindo de volta"
        description="Acesse seu workspace para continuar os atendimentos."
    >
        <template #brand
            ><a href="/"><AppBrand /></a
        ></template>
        <AppNotice v-if="status" :key="status" variant="success">{{
            status
        }}</AppNotice>
        <AppNotice v-if="error" :key="error" variant="error">{{
            error
        }}</AppNotice>
        <form @submit.prevent="submit">
            <AuthInput
                id="email"
                label="E-mail"
                v-model="form.email"
                type="email"
                autocomplete="email"
                :error="form.errors.email"
                notified
                required
                autofocus
            />
            <AuthInput
                id="password"
                label="Senha"
                v-model="form.password"
                type="password"
                autocomplete="current-password"
                :error="form.errors.password"
                notified
                required
            />
            <div class="auth-options">
                <label class="form-checkbox remember">
                    <input v-model="form.remember" type="checkbox" /> Manter
                    conectado
                </label>
                <Link v-if="canResetPassword" href="/forgot-password"
                    >Recuperar senha</Link
                >
            </div>
            <AppButton type="submit" :loading="form.processing">{{
                form.processing ? 'Entrando…' : 'Entrar'
            }}</AppButton>
        </form>
        <p v-if="canRegister" class="auth-prompt">
            Não tem conta? <Link href="/register">Fazer cadastro</Link>
        </p>
        <nav aria-label="Informações e suporte">
            <a
                v-if="page.props.brand?.privacy_url"
                :href="page.props.brand.privacy_url"
                >Privacidade</a
            >
            <a
                v-if="page.props.brand?.terms_url"
                :href="page.props.brand.terms_url"
                >Termos</a
            >
            <a href="/suporte">Suporte</a>
            <a href="/exclusao-de-conta">Solicitar exclusão</a>
        </nav>
    </AuthCard>
</template>

<style scoped>
.auth-options,
nav {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    column-gap: var(--form-button-gap);
}
nav {
    justify-content: center;
    border-top: 1px solid var(--border);
    padding-top: var(--form-label-gap);
}
nav a {
    display: inline-flex;
    align-items: center;
    min-height: var(--control-height);
    font-size: 13px;
}
</style>
