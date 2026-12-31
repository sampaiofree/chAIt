<script setup lang="ts">
import AppNotice from '@/components/AppNotice.vue';
import AuthCard from '@/components/auth/AuthCard.vue';
import AuthInput from '@/components/auth/AuthInput.vue';
import AppButton from '@/components/AppButton.vue';
import { Head, useForm, usePage } from '@inertiajs/vue3';
const form = useForm({ code: '' });
const resend = useForm({ code: '' });
const page = usePage<any>();
</script>

<template>
    <Head title="Confirme seu e-mail" />
    <AuthCard
        title="Confirme seu e-mail"
        description="Digite o código de seis dígitos enviado para seu e-mail. Ele expira em 10 minutos."
    >
        <AppNotice
            v-if="page.props.flash?.status || resend.recentlySuccessful"
            variant="success"
        >
            {{ page.props.flash?.status || 'Enviamos outro código.' }}
        </AppNotice>
        <form @submit.prevent="form.post('/register/confirm')">
            <AuthInput
                id="code"
                label="Código"
                v-model="form.code"
                inputmode="numeric"
                autocomplete="one-time-code"
                maxlength="6"
                :error="form.errors.code"
                required
            />
            <AppButton type="submit" :loading="form.processing"
                >Confirmar cadastro</AppButton
            >
        </form>
        <form @submit.prevent="resend.post('/register/resend')">
            <AppButton
                type="submit"
                variant="secondary"
                :loading="resend.processing"
                >Reenviar código</AppButton
            >
            <p
                v-for="(error, key) in resend.errors"
                :key="key"
                class="form-error"
                role="alert"
            >
                {{ error }}
            </p>
        </form>
        <p class="auth-prompt"><a href="/register">Reiniciar cadastro</a></p>
    </AuthCard>
</template>
