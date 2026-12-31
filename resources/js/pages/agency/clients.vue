<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import AgencyPage from '@/components/AgencyPage.vue';
import AgencyFormErrors from '@/components/AgencyFormErrors.vue';
import AppButton from '@/components/AppButton.vue';
import AppFormDialog from '@/components/AppFormDialog.vue';
import AppNotice from '@/components/AppNotice.vue';
import { Input } from '@/components/ui/input';

defineProps<{
    clients: {
        data: {
            id: number;
            name: string;
            icon_url: string | null;
            owner: { name: string; email: string } | null;
        }[];
        current_page: number;
        last_page: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    success?: string;
}>();
const creating = ref(false);
const entering = ref<number | null>(null);
const form = useForm({
    workspace_name: '',
    email: '',
    name: '',
    phone: '',
    password: '',
    password_confirmation: '',
});
function close() {
    creating.value = false;
    form.reset();
    form.clearErrors();
}
function save() {
    form.post('/agencia/clientes', { onSuccess: close });
}
function enter(id: number) {
    if (entering.value) return;
    entering.value = id;
    router.post(
        `/workspaces/${id}/current`,
        {},
        {
            onFinish: () => {
                entering.value = null;
            },
        },
    );
}
</script>
<template>
    <Head title="Clientes" />
    <AgencyPage
        title="Clientes"
        description="Cada workspace tem sua própria equipe, seus fluxos e uma conexão de WhatsApp."
    >
        <template #actions
            ><Link href="/agencia/configuracoes">Configurações da agência</Link
            ><AppButton @click="creating = true"
                >Novo cliente</AppButton
            ></template
        >
        <AppNotice v-if="success" variant="success">{{ success }}</AppNotice>
        <AppFormDialog
            :open="creating"
            title="Novo cliente"
            description="Informe o e-mail do administrador. Se ele já tiver uma conta nesta agência, o novo workspace será vinculado a ela sem alterar seus dados ou senha."
            :busy="form.processing"
            :dirty="form.isDirty"
            @update:open="close"
        >
            <form @submit.prevent="save">
                <fieldset
                    :disabled="form.processing"
                    class="grid gap-4 border-0 p-0"
                >
                    <AgencyFormErrors :errors="form.errors" />
                    <label class="grid gap-2"
                        >Nome do cliente / workspace<Input
                            v-model="form.workspace_name"
                            required
                            maxlength="255"
                    /></label>
                    <label class="grid gap-2"
                        >E-mail do administrador do cliente<Input
                            v-model="form.email"
                            type="email"
                            required
                    /></label>
                    <fieldset class="grid min-w-0 gap-4 border-t pt-3">
                        <legend class="pr-2 font-semibold">
                            Apenas para uma conta nova
                        </legend>
                        <p class="text-sm text-muted-foreground">
                            Preencha os dados abaixo. Combine a entrega do
                            acesso diretamente com o cliente.
                        </p>
                        <label class="grid gap-2"
                            >Nome do administrador<Input
                                v-model="form.name"
                                maxlength="255"
                        /></label>
                        <label class="grid gap-2"
                            >WhatsApp com DDI<Input
                                v-model="form.phone"
                                type="tel"
                        /></label>
                        <label class="grid gap-2"
                            >Senha inicial<Input
                                v-model="form.password"
                                type="password"
                                autocomplete="new-password"
                        /></label>
                        <label class="grid gap-2"
                            >Confirmar senha<Input
                                v-model="form.password_confirmation"
                                type="password"
                                autocomplete="new-password"
                        /></label>
                    </fieldset>
                    <AppButton type="submit" :loading="form.processing"
                        >Criar cliente</AppButton
                    >
                </fieldset>
            </form>
        </AppFormDialog>
        <section class="panel" aria-label="Carteira de clientes">
            <article
                v-for="client in clients.data"
                :key="client.id"
                class="record"
            >
                <div class="record-info">
                    <strong>{{ client.name }}</strong
                    ><span v-if="client.owner"
                        >{{ client.owner.name }} ·
                        {{ client.owner.email }}</span
                    >
                </div>
                <AppButton
                    variant="secondary"
                    :loading="entering === client.id"
                    :disabled="entering !== null"
                    @click="enter(client.id)"
                    >Entrar no ambiente</AppButton
                >
            </article>
            <div v-if="!clients.data.length">
                <h2>Sua carteira está vazia</h2>
                <p>
                    Cadastre o primeiro cliente para começar a configurar o
                    atendimento.
                </p>
            </div>
            <nav
                v-if="clients.last_page > 1"
                class="pagination"
                aria-label="Paginação"
            >
                <Link v-if="clients.prev_page_url" :href="clients.prev_page_url"
                    >Anterior</Link
                ><span
                    >Página {{ clients.current_page }} de
                    {{ clients.last_page }}</span
                ><Link
                    v-if="clients.next_page_url"
                    :href="clients.next_page_url"
                    >Próxima</Link
                >
            </nav>
        </section>
    </AgencyPage>
</template>
