<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import AgencyPage from '@/components/AgencyPage.vue';
import AgencyFormErrors from '@/components/AgencyFormErrors.vue';
import AppButton from '@/components/AppButton.vue';
import AppNotice from '@/components/AppNotice.vue';
import { Input } from '@/components/ui/input';

const props = defineProps<{
    agency: {
        name: string;
        domain: string;
        support_email: string | null;
        terms_url: string | null;
        privacy_url: string | null;
        logo_url: string | null;
        favicon_url: string | null;
    };
    smtp: {
        host?: string;
        port?: number;
        security?: string;
        username?: string;
        from_address?: string;
        from_name?: string;
    };
    smtpConfigured: boolean;
    success?: string;
}>();
const brand = useForm({
    name: props.agency.name,
    support_email: props.agency.support_email ?? '',
    terms_url: props.agency.terms_url ?? '',
    privacy_url: props.agency.privacy_url ?? '',
    logo: null as File | null,
    favicon: null as File | null,
    remove_logo: false,
    remove_favicon: false,
});
const smtp = useForm({
    host: props.smtp.host ?? '',
    port: props.smtp.port ?? 587,
    security: props.smtp.security ?? 'tls',
    username: props.smtp.username ?? '',
    password: '',
    from_address: props.smtp.from_address ?? '',
    from_name: props.smtp.from_name ?? props.agency.name,
});
const test = useForm({});
function file(event: Event): File | null {
    return (event.target as HTMLInputElement).files?.[0] ?? null;
}
function saveBrand() {
    brand.post('/agencia/configuracoes', {
        preserveScroll: true,
        onSuccess: () => {
            brand.logo = null;
            brand.favicon = null;
            brand.remove_logo = false;
            brand.remove_favicon = false;
        },
    });
}
function saveSmtp() {
    smtp.put('/agencia/configuracoes/smtp', {
        preserveScroll: true,
        onSuccess: () => smtp.reset('password'),
    });
}
</script>
<template>
    <Head title="Configurações da agência" />
    <AgencyPage
        title="Configurações da agência"
        :description="`Endereço de acesso: ${agency.domain}`"
    >
        <template #actions
            ><Link href="/agencia/clientes">Voltar aos clientes</Link></template
        >
        <AppNotice v-if="success" :key="success" variant="success">{{
            success
        }}</AppNotice>
        <section class="panel">
            <h2>Marca e contato</h2>
            <p>
                Seu domínio é gerenciado pela administração da plataforma. As
                cores e o layout são os mesmos em todos os ambientes.
            </p>
            <form @submit.prevent="saveBrand">
                <fieldset :disabled="brand.processing" class="form-fields">
                    <AgencyFormErrors :errors="brand.errors" />
                    <label class="form-field"
                        >Nome da agência<Input
                            v-model="brand.name"
                            required
                            maxlength="255"
                    /></label>
                    <label class="form-field"
                        >E-mail de suporte<Input
                            v-model="brand.support_email"
                            type="email"
                    /></label>
                    <label class="form-field"
                        >Link dos termos de uso<Input
                            v-model="brand.terms_url"
                            type="url"
                            placeholder="https://"
                    /></label>
                    <label class="form-field"
                        >Link da política de privacidade<Input
                            v-model="brand.privacy_url"
                            type="url"
                            placeholder="https://"
                    /></label>
                    <label class="form-field"
                        >Logo<img
                            v-if="agency.logo_url"
                            :src="agency.logo_url"
                            alt="Logo atual"
                            class="preview"
                        /><input
                            type="file"
                            accept="image/png,image/jpeg,image/webp"
                            @change="brand.logo = file($event)"
                        /><small
                            >PNG, JPG ou WebP, até 2 MB. A imagem será
                            preservada nos temas claro e escuro.</small
                        ></label
                    >
                    <label v-if="agency.logo_url" class="row-actions"
                        ><input
                            v-model="brand.remove_logo"
                            type="checkbox"
                        />Remover logo atual</label
                    >
                    <label class="form-field"
                        >Favicon<img
                            v-if="agency.favicon_url"
                            :src="agency.favicon_url"
                            alt="Favicon atual"
                            width="32"
                            height="32"
                        /><input
                            type="file"
                            accept="image/png"
                            @change="brand.favicon = file($event)"
                        /><small>PNG, até 512 KB.</small></label
                    >
                    <label v-if="agency.favicon_url" class="row-actions"
                        ><input
                            v-model="brand.remove_favicon"
                            type="checkbox"
                        />Remover favicon atual</label
                    >
                    <div>
                        <AppButton type="submit" :loading="brand.processing"
                            >Salvar identidade</AppButton
                        >
                    </div>
                </fieldset>
            </form>
        </section>
        <section class="panel">
            <h2>Envio de e-mails</h2>
            <p>
                Configure o SMTP usado para recuperação de senha e mensagens do
                sistema. A senha salva não será exibida.
            </p>
            <form @submit.prevent="saveSmtp">
                <fieldset :disabled="smtp.processing" class="form-fields">
                    <AgencyFormErrors :errors="smtp.errors" />
                    <label class="form-field"
                        >Servidor SMTP<Input
                            v-model="smtp.host"
                            required
                            placeholder="smtp.seuprovedor.com"
                    /></label>
                    <label class="form-field"
                        >Porta<Input
                            v-model="smtp.port"
                            type="number"
                            required
                            min="1"
                            max="65535"
                    /></label>
                    <label class="form-field"
                        >Segurança<select v-model="smtp.security">
                            <option value="tls">STARTTLS</option>
                            <option value="ssl">TLS implícito (SSL)</option>
                        </select></label
                    >
                    <label class="form-field"
                        >Usuário<Input
                            v-model="smtp.username"
                            required
                            autocomplete="off"
                    /></label>
                    <div class="form-field">
                        <label for="agency-smtp-password">Senha SMTP</label
                        ><Input
                            id="agency-smtp-password"
                            v-model="smtp.password"
                            type="password"
                            autocomplete="new-password"
                            :required="!smtpConfigured"
                            :aria-describedby="
                                smtpConfigured
                                    ? 'agency-smtp-password-help'
                                    : undefined
                            "
                        /><small
                            v-if="smtpConfigured"
                            id="agency-smtp-password-help"
                            >Deixe em branco para manter a senha salva.</small
                        >
                    </div>
                    <label class="form-field"
                        >E-mail do remetente<Input
                            v-model="smtp.from_address"
                            type="email"
                            required
                    /></label>
                    <label class="form-field"
                        >Nome do remetente<Input
                            v-model="smtp.from_name"
                            required
                    /></label>
                    <div>
                        <AppButton type="submit" :loading="smtp.processing"
                            >Salvar SMTP</AppButton
                        >
                    </div>
                </fieldset>
            </form>
            <form
                class="mt-6 grid gap-3"
                @submit.prevent="
                    test.post('/agencia/configuracoes/smtp/testar', {
                        preserveScroll: true,
                    })
                "
            >
                <AgencyFormErrors :errors="test.errors" />
                <p role="status">
                    {{
                        smtp.isDirty
                            ? 'Salve as alterações do SMTP para enviar um teste.'
                            : smtpConfigured
                              ? 'Configuração salva. Envie um teste para confirmar o funcionamento.'
                              : 'Configure e salve o SMTP antes de testar. Sem ele, a recuperação de senha não poderá enviar e-mails.'
                    }}
                </p>
                <div>
                    <AppButton
                        type="submit"
                        variant="secondary"
                        :disabled="
                            !smtpConfigured || smtp.processing || smtp.isDirty
                        "
                        :loading="test.processing"
                        >Enviar teste ao meu e-mail</AppButton
                    >
                </div>
            </form>
        </section>
    </AgencyPage>
</template>
