<script setup lang="ts">
import AppFieldHelp from '@/components/AppFieldHelp.vue';
import AppNotice from '@/components/AppNotice.vue';
import { Head, useForm, usePage } from '@inertiajs/vue3';
import SettingsLayout from '@/layouts/SettingsLayout.vue';
import AppButton from '@/components/AppButton.vue';
import { Input } from '@/components/ui/input';
import PhoneInput from '@/components/PhoneInput.vue';
const page = usePage<any>();
const form = useForm({
    name: page.props.auth?.user?.name || '',
    email: page.props.auth?.user?.email || '',
    phone: page.props.auth?.user?.phone || '',
});
const csrfToken =
    document
        .querySelector('meta[name="csrf-token"]')
        ?.getAttribute('content') || '';
const deletion = useForm({ password: '' });
function save() {
    if (form.processing) return;
    form.patch('/settings/profile', { preserveScroll: true });
}
</script>
<template>
    <Head title="Meu perfil" /><SettingsLayout active="profile"
        ><section>
            <h1>Meu perfil</h1>
            <p>Atualize os dados da sua conta.</p>
            <div class="settings-card">
                <form @submit.prevent="save">
                    <fieldset :disabled="form.processing" class="form-fields">
                        <div class="form-field">
                            <label for="profile-name">Nome</label
                            ><Input
                                id="profile-name"
                                v-model="form.name"
                                autocomplete="name"
                                required
                                :aria-invalid="!!form.errors.name"
                                :aria-describedby="
                                    form.errors.name
                                        ? 'profile-name-error'
                                        : undefined
                                "
                            /><small
                                id="profile-name-error"
                                v-if="form.errors.name"
                                class="form-error"
                                role="alert"
                                >{{ form.errors.name }}</small
                            >
                        </div>
                        <div class="form-field">
                            <label for="profile-email">Email</label
                            ><Input
                                id="profile-email"
                                v-model="form.email"
                                type="email"
                                autocomplete="email"
                                required
                                :aria-invalid="!!form.errors.email"
                                :aria-describedby="
                                    form.errors.email
                                        ? 'profile-email-error'
                                        : undefined
                                "
                            /><small
                                id="profile-email-error"
                                v-if="form.errors.email"
                                class="form-error"
                                role="alert"
                                >{{ form.errors.email }}</small
                            >
                        </div>
                        <div class="form-field">
                            <label for="profile-phone"
                                >Telefone / WhatsApp</label
                            >
                            <PhoneInput
                                id="profile-phone"
                                v-model="form.phone"
                                required
                                :aria-invalid="!!form.errors.phone"
                                :aria-describedby="
                                    form.errors.phone
                                        ? 'profile-phone-help profile-phone-error'
                                        : 'profile-phone-help'
                                "
                            />
                            <AppFieldHelp
                                id="profile-phone-help"
                                label="Formato do telefone"
                                >Informe DDI + número, somente dígitos. Ex.:
                                5511999999999.</AppFieldHelp
                            >
                            <small
                                v-if="form.errors.phone"
                                id="profile-phone-error"
                                class="form-error"
                                role="alert"
                                >{{ form.errors.phone }}</small
                            >
                        </div>
                    </fieldset>
                    <AppNotice v-if="form.recentlySuccessful" variant="success">
                        Perfil atualizado.
                    </AppNotice>
                    <div class="form-actions">
                        <AppButton type="submit" :loading="form.processing"
                            >Salvar alterações</AppButton
                        >
                    </div>
                </form>
            </div>
            <section class="settings-card deletion-card">
                <h2>Solicitar exclusão da conta</h2>
                <p id="deletion-warning">
                    Ao enviar o pedido,
                    <strong>seu acesso será bloqueado imediatamente</strong>. A
                    administração analisará a solicitação. Os dados não serão
                    excluídos automaticamente.
                </p>
                <form @submit.prevent="deletion.delete('/settings/profile')">
                    <div class="deletion-field">
                        <label for="deletion-password">Senha</label>
                        <Input
                            id="deletion-password"
                            v-model="deletion.password"
                            type="password"
                            autocomplete="current-password"
                            required
                            :aria-invalid="!!deletion.errors.password"
                            :aria-describedby="
                                deletion.hasErrors
                                    ? 'deletion-warning deletion-error'
                                    : 'deletion-warning'
                            "
                        />
                        <p
                            v-if="deletion.hasErrors"
                            id="deletion-error"
                            class="form-error"
                            role="alert"
                        >
                            {{ Object.values(deletion.errors).join(' ') }}
                        </p>
                    </div>
                    <div class="form-actions">
                        <AppButton
                            type="submit"
                            variant="danger"
                            :loading="deletion.processing"
                            >Solicitar exclusão</AppButton
                        >
                    </div>
                </form>
            </section>
            <nav class="account-links" aria-label="Informações e suporte">
                <a href="/privacidade">Privacidade</a>
                <a href="/termos">Termos</a>
                <a href="/suporte">Suporte</a>
            </nav>
            <form class="logout-form" method="post" action="/logout">
                <input
                    type="hidden"
                    name="_token"
                    :value="csrfToken"
                /><AppButton type="submit" variant="secondary"
                    >Sair da conta</AppButton
                >
            </form>
        </section></SettingsLayout
    >
</template>
<style scoped>
.settings-card.deletion-card {
    border-color: color-mix(in srgb, var(--danger) 45%, var(--border));
}
.deletion-card h2 {
    color: var(--danger);
    font-size: 16px;
    font-weight: 600;
    margin-bottom: var(--form-label-gap);
}
.deletion-field {
    display: grid;
    gap: var(--form-label-gap);
}
.deletion-field label {
    font-size: 13px;
    font-weight: 500;
}
.account-links {
    display: flex;
    column-gap: var(--form-field-gap);
    flex-wrap: wrap;
    margin: var(--form-field-gap) 0;
}
.account-links a {
    display: inline-flex;
    align-items: center;
    min-height: var(--control-height);
    color: var(--link);
    text-decoration: underline;
    text-underline-offset: 3px;
}
</style>
