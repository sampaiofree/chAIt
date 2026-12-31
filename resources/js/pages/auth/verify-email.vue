<script setup lang="ts">
import AppNotice from '@/components/AppNotice.vue';
import AuthCard from '@/components/auth/AuthCard.vue';
import AppButton from '@/components/AppButton.vue';
import { Head, usePage } from '@inertiajs/vue3';
const page = usePage<any>();
</script>

<template>
    <Head title="Verifique seu e-mail" />
    <AuthCard
        title="Verifique seu e-mail"
        description="Para confirmar seu endereço, abra o link de verificação enviado para o e-mail da sua conta."
    >
        <AppNotice
            v-if="page.props.status === 'verification-link-sent'"
            variant="success"
        >
            Enviamos um novo link de verificação para o seu e-mail.
        </AppNotice>
        <form method="post" action="/email/verification-notification">
            <input type="hidden" name="_token" :value="page.props.csrf_token" />
            <AppButton type="submit">Reenviar link</AppButton>
        </form>
        <form method="post" action="/logout">
            <input type="hidden" name="_token" :value="page.props.csrf_token" />
            <AppButton type="submit" variant="secondary">Sair</AppButton>
        </form>
    </AuthCard>
</template>
