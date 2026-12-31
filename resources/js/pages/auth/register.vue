<script setup lang="ts">
import AuthCard from '@/components/auth/AuthCard.vue';
import AuthInput from '@/components/auth/AuthInput.vue';
import AppBrand from '@/components/AppBrand.vue';
import AppButton from '@/components/AppButton.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
const form = useForm({
    name: '',
    email: '',
    password: '',
    password_confirmation: '',
    terms: false,
});
</script>

<template>
    <Head title="Criar conta" />
    <AuthCard title="Crie sua conta">
        <template #brand
            ><a href="/"><AppBrand /></a
        ></template>
        <form @submit.prevent="form.post('/register')">
            <AuthInput
                id="name"
                label="Nome"
                v-model="form.name"
                autocomplete="name"
                :error="form.errors.name"
                required
            />
            <AuthInput
                id="email"
                label="E-mail"
                v-model="form.email"
                type="email"
                autocomplete="email"
                :error="form.errors.email"
                required
            />
            <AuthInput
                id="password"
                label="Senha"
                v-model="form.password"
                type="password"
                autocomplete="new-password"
                :error="form.errors.password"
                required
            />
            <AuthInput
                id="password-confirmation"
                label="Confirmar senha"
                v-model="form.password_confirmation"
                type="password"
                autocomplete="new-password"
                :error="form.errors.password_confirmation"
                required
            />
            <div class="form-field">
                <label class="form-checkbox">
                    <input
                        v-model="form.terms"
                        type="checkbox"
                        :aria-invalid="form.errors.terms ? true : undefined"
                        :aria-describedby="
                            form.errors.terms ? 'terms-error' : undefined
                        "
                        required
                    />
                    <span
                        >Aceito os <a href="/termos">termos de uso</a> e li a
                        <a href="/privacidade">política de privacidade</a
                        >.</span
                    >
                </label>
                <p
                    v-if="form.errors.terms"
                    id="terms-error"
                    class="form-error"
                    role="alert"
                >
                    {{ form.errors.terms }}
                </p>
            </div>
            <AppButton type="submit" :loading="form.processing"
                >Criar conta</AppButton
            >
        </form>
        <p class="auth-prompt">
            Já tem conta? <Link href="/login">Entrar</Link>
        </p>
    </AuthCard>
</template>
