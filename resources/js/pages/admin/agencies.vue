<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import AgencyPage from '@/components/AgencyPage.vue';
import AgencyFormErrors from '@/components/AgencyFormErrors.vue';
import AppButton from '@/components/AppButton.vue';
import AppFormDialog from '@/components/AppFormDialog.vue';
import AppNotice from '@/components/AppNotice.vue';
import { Input } from '@/components/ui/input';

type Agency = {
    id: number;
    name: string;
    domain: string;
    principal_name: string;
    principal_email: string;
    principal_phone: string;
    workspaces_count?: number;
};
const props = defineProps<{
    agencies: {
        data: Agency[];
        current_page: number;
        last_page: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    editingAgency?: Agency | null;
    success?: string;
}>();
const creating = ref(false);
const form = useForm({
    name: '',
    domain: '',
    principal_name: '',
    principal_email: '',
    principal_phone: '',
    password: '',
    password_confirmation: '',
});
watch(
    () => props.editingAgency,
    (agency) => {
        form.defaults({
            name: agency?.name ?? '',
            domain: agency?.domain ?? '',
            principal_name: agency?.principal_name ?? '',
            principal_email: agency?.principal_email ?? '',
            principal_phone: agency?.principal_phone ?? '',
            password: '',
            password_confirmation: '',
        });
        form.reset();
        form.clearErrors();
    },
    { immediate: true },
);
function close() {
    creating.value = false;
    form.reset();
    form.clearErrors();
    if (props.editingAgency) router.get('/admin/agencias');
}
function save() {
    const options = { preserveScroll: true, onSuccess: close };
    if (props.editingAgency)
        form.patch(`/admin/agencias/${props.editingAgency.id}`, options);
    else form.post('/admin/agencias', options);
}
</script>
<template>
    <Head title="Agências" />
    <AgencyPage
        title="Agências"
        description="Gerencie os ambientes e os administradores das agências."
    >
        <template #actions
            ><Link href="/admin/usuarios">Usuários Chait</Link
            ><AppButton @click="creating = true"
                >Nova agência</AppButton
            ></template
        >
        <AppNotice v-if="success" variant="success">{{ success }}</AppNotice>
        <AppFormDialog
            :open="creating || !!editingAgency"
            :title="editingAgency ? 'Editar agência' : 'Nova agência'"
            description="O domínio será configurado manualmente. O administrador receberá o acesso diretamente de você."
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
                    <h2 class="font-semibold">Dados da agência</h2>
                    <label class="grid gap-2"
                        >Nome da agência<Input
                            v-model="form.name"
                            required
                            maxlength="255"
                    /></label>
                    <label class="grid gap-2"
                        >Domínio<Input
                            v-model="form.domain"
                            placeholder="chat.agencia.com.br"
                            required
                            maxlength="253"
                    /></label>
                    <h2 class="border-t pt-4 font-semibold">
                        Acesso do administrador
                    </h2>
                    <label class="grid gap-2"
                        >Nome do administrador<Input
                            v-model="form.principal_name"
                            required
                            maxlength="255"
                    /></label>
                    <label class="grid gap-2"
                        >E-mail do administrador<Input
                            v-model="form.principal_email"
                            type="email"
                            required
                    /></label>
                    <label class="grid gap-2"
                        >WhatsApp com DDI<Input
                            v-model="form.principal_phone"
                            type="tel"
                            required
                    /></label>
                    <label class="grid gap-2"
                        >{{
                            editingAgency
                                ? 'Nova senha (opcional)'
                                : 'Senha inicial'
                        }}<Input
                            v-model="form.password"
                            type="password"
                            autocomplete="new-password"
                            :required="!editingAgency"
                    /></label>
                    <label class="grid gap-2"
                        >Confirmar senha<Input
                            v-model="form.password_confirmation"
                            type="password"
                            autocomplete="new-password"
                            :required="!!form.password"
                    /></label>
                    <AppButton type="submit" :loading="form.processing"
                        >Salvar agência</AppButton
                    >
                </fieldset>
            </form>
        </AppFormDialog>
        <section class="panel" aria-label="Lista de agências">
            <article
                v-for="agency in agencies.data"
                :key="agency.id"
                class="record"
            >
                <div class="record-info">
                    <strong>{{ agency.name }}</strong
                    ><span>{{ agency.domain }}</span
                    ><span
                        >{{ agency.principal_name }} ·
                        {{ agency.principal_email }}</span
                    ><span
                        >{{ agency.workspaces_count }}
                        {{
                            agency.workspaces_count === 1
                                ? 'workspace'
                                : 'workspaces'
                        }}</span
                    >
                </div>
                <Link
                    :href="`/admin/agencias/${agency.id}/editar`"
                    :aria-label="`Editar ${agency.name}`"
                    >Editar</Link
                >
            </article>
            <p v-if="!agencies.data.length">Nenhuma agência cadastrada.</p>
            <nav
                v-if="agencies.last_page > 1"
                class="pagination"
                aria-label="Paginação"
            >
                <Link
                    v-if="agencies.prev_page_url"
                    :href="agencies.prev_page_url"
                    >Anterior</Link
                ><span
                    >Página {{ agencies.current_page }} de
                    {{ agencies.last_page }}</span
                ><Link
                    v-if="agencies.next_page_url"
                    :href="agencies.next_page_url"
                    >Próxima</Link
                >
            </nav>
        </section>
    </AgencyPage>
</template>
