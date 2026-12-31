<script setup lang="ts">
import AppFieldHelp from '@/components/AppFieldHelp.vue';
import AppNotice from '@/components/AppNotice.vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { Plus, Users, ShieldCheck } from '@lucide/vue';
import SettingsLayout from '@/layouts/SettingsLayout.vue';
import AppButton from '@/components/AppButton.vue';
import AppFormDialog from '@/components/AppFormDialog.vue';
import { Input } from '@/components/ui/input';
import { Checkbox } from '@/components/ui/checkbox';
import PhoneInput from '@/components/PhoneInput.vue';

type Member = {
    id: number;
    name: string;
    email: string;
    role: string;
    can_view_leads: boolean;
    can_edit_leads: boolean;
    can_create_tags: boolean;
    can_create_contact_fields: boolean;
    can_view_unassigned: boolean;
    can_view_own: boolean;
    can_view_all: boolean;
    can_manage_flows: boolean;
    can_use_flow_assistant: boolean;
};
type Permission =
    | 'can_view_leads'
    | 'can_edit_leads'
    | 'can_create_tags'
    | 'can_create_contact_fields'
    | 'can_view_unassigned'
    | 'can_view_own'
    | 'can_view_all'
    | 'can_manage_flows'
    | 'can_use_flow_assistant';
const props = defineProps<{
    workspace: { id: number; name: string };
    members: Member[];
}>();
const page = usePage<any>();
const isAdmin = computed(() => page.props.isAdmin === true);
const form = useForm({
    name: '',
    email: '',
    phone: '',
    password: '',
    password_confirmation: '',
    can_view_unassigned: false,
    can_view_own: true,
    can_view_all: false,
    can_manage_flows: false,
    can_use_flow_assistant: false,
});
const open = ref(false);
const success = ref('');
const permissionError = ref('');
const savingMembers = ref(new Set<number>());
function setOpen(value: boolean) {
    open.value = value;
    if (!value) {
        form.reset();
        form.clearErrors();
    }
}
function openMemberForm(event: MouseEvent) {
    if (event.currentTarget instanceof HTMLElement) {
        event.currentTarget.focus({ preventScroll: true });
    }
    setOpen(true);
}
function addMember() {
    if (form.processing) return;
    success.value = '';
    form.post(`/workspaces/${props.workspace.id}/members`, {
        preserveScroll: true,
        onSuccess: () => {
            setOpen(false);
            success.value = 'Usuário adicionado à equipe.';
        },
    });
}
function update(
    member: Member,
    permission: Permission,
    value: boolean | 'indeterminate',
) {
    if (savingMembers.value.has(member.id)) return;
    permissionError.value = '';
    savingMembers.value.add(member.id);
    router.patch(
        `/workspaces/${props.workspace.id}/members/${member.id}/permissions`,
        { [permission]: value === true },
        {
            preserveScroll: true,
            onError: () => {
                permissionError.value =
                    'Não foi possível atualizar a permissão. Tente novamente.';
            },
            onFinish: () => {
                savingMembers.value.delete(member.id);
            },
        },
    );
}
const roleName = (role: string) =>
    ({
        owner: 'Proprietário',
        admin: 'Administrador',
        manager: 'Gestor',
        agent: 'Atendente',
    })[role] ?? role;
</script>
<template>
    <Head title="Equipe" />
    <SettingsLayout active="team">
        <section>
            <header class="team-header">
                <div>
                    <h1>Equipe</h1>
                    <p>
                        Gerencie os usuários e as permissões de
                        {{ workspace.name }}.
                        <template v-if="isAdmin">
                            As alterações nas permissões são salvas
                            automaticamente.
                        </template>
                    </p>
                </div>
                <AppButton v-if="isAdmin" @click="openMemberForm"
                    ><Plus :size="16" />Adicionar usuário</AppButton
                >
            </header>
            <AppNotice v-if="success" :key="success" variant="success">
                {{ success }}
            </AppNotice>
            <AppNotice
                v-if="permissionError"
                :key="permissionError"
                variant="error"
            >
                {{ permissionError }}
            </AppNotice>
            <div class="members-card">
                <div class="members-caption">
                    <Users :size="18" />
                    <h2>Usuários do workspace</h2>
                    <span>{{ members.length }}</span>
                </div>
                <div v-if="!members.length" class="empty">
                    Nenhum usuário cadastrado.
                </div>
                <article
                    v-for="member in members"
                    :key="member.id"
                    class="member-row"
                >
                    <div class="member-identity">
                        <span class="member-avatar">{{
                            member.name
                                .split(/\s+/)
                                .slice(0, 2)
                                .map((part) => part[0])
                                .join('')
                                .toUpperCase()
                        }}</span>
                        <div>
                            <strong>{{ member.name }}</strong
                            ><small>{{ member.email }}</small
                            ><span class="role-badge">{{
                                roleName(member.role)
                            }}</span>
                            <span
                                v-if="savingMembers.has(member.id)"
                                role="status"
                                class="member-saving"
                                >Salvando…</span
                            >
                        </div>
                    </div>
                    <div
                        v-if="
                            member.role === 'agent' || member.role === 'manager'
                        "
                        class="member-permissions"
                        :aria-busy="savingMembers.has(member.id)"
                    >
                        <fieldset class="chat-permissions permission-group">
                            <legend>Conversas</legend>
                            <label
                                v-for="permission in [
                                    ['can_view_own', 'Ver próprias conversas'],
                                    [
                                        'can_view_unassigned',
                                        'Ver conversas não atribuídas',
                                    ],
                                    ['can_view_all', 'Ver todas as conversas'],
                                ] as const"
                                :key="permission[0]"
                                class="form-checkbox"
                                :for="`${permission[0]}-${member.id}`"
                            >
                                <Checkbox
                                    :id="`${permission[0]}-${member.id}`"
                                    :model-value="member[permission[0]]"
                                    :disabled="
                                        !isAdmin || savingMembers.has(member.id)
                                    "
                                    @update:model-value="
                                        update(member, permission[0], $event)
                                    "
                                />
                                {{ permission[1] }}
                            </label>
                            <small
                                >“Ver todas” inclui as próprias conversas, as de
                                outros atendentes e as não atribuídas.</small
                            >
                        </fieldset>
                        <fieldset class="permission-group">
                            <legend>Leads e dados de contato</legend>
                            <label
                                v-for="permission in [
                                    ['can_view_leads', 'Visualizar leads'],
                                    ['can_edit_leads', 'Editar leads'],
                                    ['can_create_tags', 'Criar etiquetas'],
                                    [
                                        'can_create_contact_fields',
                                        'Criar campos personalizados',
                                    ],
                                ] as const"
                                :key="permission[0]"
                                class="form-checkbox"
                                :for="`${permission[0]}-${member.id}`"
                            >
                                <Checkbox
                                    :id="`${permission[0]}-${member.id}`"
                                    :model-value="member[permission[0]]"
                                    :disabled="
                                        !isAdmin || savingMembers.has(member.id)
                                    "
                                    @update:model-value="
                                        update(member, permission[0], $event)
                                    "
                                />{{ permission[1] }}
                            </label>
                        </fieldset>
                        <fieldset class="permission-group">
                            <legend>Fluxos e IA</legend>
                            <label
                                class="form-checkbox"
                                :for="`flows-${member.id}`"
                                ><Checkbox
                                    :id="`flows-${member.id}`"
                                    :model-value="member.can_manage_flows"
                                    :disabled="
                                        !isAdmin || savingMembers.has(member.id)
                                    "
                                    @update:model-value="
                                        update(
                                            member,
                                            'can_manage_flows',
                                            $event,
                                        )
                                    "
                                />Criar e editar fluxos</label
                            >
                            <label
                                class="form-checkbox"
                                :for="`assistant-${member.id}`"
                                ><Checkbox
                                    :id="`assistant-${member.id}`"
                                    :model-value="member.can_use_flow_assistant"
                                    :disabled="
                                        !isAdmin || savingMembers.has(member.id)
                                    "
                                    @update:model-value="
                                        update(
                                            member,
                                            'can_use_flow_assistant',
                                            $event,
                                        )
                                    "
                                />Utilizar Assistente IA</label
                            >
                        </fieldset>
                    </div>
                    <span v-else class="admin-access"
                        ><ShieldCheck :size="16" />Acesso administrativo</span
                    >
                </article>
            </div>
        </section>
    </SettingsLayout>
    <AppFormDialog
        :open="open"
        title="Adicionar usuário"
        description="Informe os dados da conta. Um email já cadastrado será vinculado ao workspace sem alterar seus dados."
        :busy="form.processing"
        :dirty="form.isDirty"
        @update:open="setOpen"
        v-slot="{ close }"
    >
        <form @submit.prevent="addMember">
            <fieldset
                class="form-fields team-fields"
                :disabled="form.processing"
            >
                <div class="form-field">
                    <label for="member-name">Nome</label
                    ><Input
                        id="member-name"
                        v-model="form.name"
                        autocomplete="name"
                        :aria-invalid="!!form.errors.name"
                        :aria-describedby="
                            form.errors.name
                                ? 'member-name-help member-name-error'
                                : 'member-name-help'
                        "
                    /><AppFieldHelp id="member-name-help" label="Ajuda"
                        >Obrigatório para uma nova conta.</AppFieldHelp
                    ><small
                        id="member-name-error"
                        v-if="form.errors.name"
                        class="form-error"
                        role="alert"
                        >{{ form.errors.name }}</small
                    >
                </div>
                <div class="form-field">
                    <label for="member-email">Email</label
                    ><Input
                        id="member-email"
                        v-model="form.email"
                        type="email"
                        autocomplete="email"
                        required
                        :aria-invalid="!!form.errors.email"
                        :aria-describedby="
                            form.errors.email ? 'member-email-error' : undefined
                        "
                    /><small
                        id="member-email-error"
                        v-if="form.errors.email"
                        class="form-error"
                        role="alert"
                        >{{ form.errors.email }}</small
                    >
                </div>
                <div class="form-field">
                    <label for="member-phone">Número do WhatsApp</label>
                    <PhoneInput
                        id="member-phone"
                        v-model="form.phone"
                        :aria-invalid="!!form.errors.phone"
                        :aria-describedby="
                            form.errors.phone
                                ? 'member-phone-help member-phone-error'
                                : 'member-phone-help'
                        "
                    />
                    <AppFieldHelp id="member-phone-help" label="Ajuda"
                        >Obrigatório para novas contas. Informe DDI + número,
                        somente dígitos. Ex.: 5511999999999.</AppFieldHelp
                    >
                    <small
                        v-if="form.errors.phone"
                        id="member-phone-error"
                        class="form-error"
                        role="alert"
                        >{{ form.errors.phone }}</small
                    >
                </div>
                <div class="form-field">
                    <label for="member-password">Senha inicial</label
                    ><Input
                        id="member-password"
                        v-model="form.password"
                        type="password"
                        autocomplete="new-password"
                        :aria-invalid="!!form.errors.password"
                        :aria-describedby="
                            form.errors.password
                                ? 'member-password-help member-password-error'
                                : 'member-password-help'
                        "
                    /><AppFieldHelp id="member-password-help" label="Ajuda"
                        >Obrigatória para uma nova conta.</AppFieldHelp
                    ><small
                        id="member-password-error"
                        v-if="form.errors.password"
                        class="form-error"
                        role="alert"
                        >{{ form.errors.password }}</small
                    >
                </div>
                <div class="form-field">
                    <label for="member-confirm">Confirmar senha</label
                    ><Input
                        id="member-confirm"
                        v-model="form.password_confirmation"
                        type="password"
                        autocomplete="new-password"
                        :aria-invalid="!!form.errors.password_confirmation"
                        :aria-describedby="
                            form.errors.password_confirmation
                                ? 'member-confirm-error'
                                : undefined
                        "
                    /><small
                        id="member-confirm-error"
                        v-if="form.errors.password_confirmation"
                        class="form-error"
                        role="alert"
                        >{{ form.errors.password_confirmation }}</small
                    >
                </div>
            </fieldset>
            <fieldset
                class="form-fields permission-fields"
                :disabled="form.processing"
            >
                <legend>Permissões</legend>
                <fieldset class="chat-permissions permission-group">
                    <legend>Conversas</legend>
                    <small
                        >“Ver todas” inclui as próprias conversas, as de outros
                        atendentes e as não atribuídas.</small
                    >
                    <label class="form-checkbox" for="member-own"
                        ><Checkbox
                            id="member-own"
                            v-model="form.can_view_own"
                        />Ver próprias conversas</label
                    >
                    <label class="form-checkbox" for="member-all"
                        ><Checkbox
                            id="member-all"
                            v-model="form.can_view_all"
                        />Ver todas as conversas</label
                    >
                    <label class="form-checkbox" for="member-unassigned"
                        ><Checkbox
                            id="member-unassigned"
                            v-model="form.can_view_unassigned"
                            :disabled="form.processing"
                        />Ver conversas não atribuídas</label
                    >
                </fieldset>
                <fieldset class="permission-group">
                    <legend>Fluxos e IA</legend>
                    <label class="form-checkbox" for="member-flows"
                        ><Checkbox
                            id="member-flows"
                            v-model="form.can_manage_flows"
                            :disabled="form.processing"
                        />Criar e editar fluxos</label
                    >
                    <label class="form-checkbox" for="member-assistant"
                        ><Checkbox
                            id="member-assistant"
                            v-model="form.can_use_flow_assistant"
                            :disabled="form.processing"
                        />Utilizar Assistente IA</label
                    >
                </fieldset>
            </fieldset>
            <div class="form-actions">
                <AppButton
                    variant="secondary"
                    :disabled="form.processing"
                    @click="close()"
                    >Cancelar</AppButton
                ><AppButton type="submit" :loading="form.processing">{{
                    form.processing ? 'Adicionando…' : 'Adicionar à equipe'
                }}</AppButton>
            </div>
        </form>
    </AppFormDialog>
</template>
<style scoped>
.team-header {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 16px;
    margin-bottom: var(--section-gap);
}
.team-header p {
    color: var(--text-secondary);
    overflow-wrap: anywhere;
    line-height: 1.6;
    margin: 0;
}
.team-header > button {
    flex: none;
}
.members-card {
    container-type: inline-size;
    border: 1px solid var(--border);
    border-radius: var(--radius-card);
    background: var(--card);
    overflow: hidden;
}
.members-caption {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 16px var(--card-padding);
    border-bottom: 1px solid var(--border);
}
.members-caption svg {
    color: var(--muted-foreground);
}
.members-caption h2 {
    font-size: 16px;
    font-weight: 600;
}
.members-caption > span {
    font-size: 12px;
    background: var(--secondary);
    border-radius: 6px;
    padding: 2px 7px;
    color: var(--muted-foreground);
}
.member-row {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    flex-wrap: wrap;
    padding: var(--card-padding);
    gap: 16px;
    border-bottom: 1px solid var(--border);
}
.member-row:last-child {
    border-bottom: 0;
}
.member-identity {
    display: flex;
    align-items: flex-start;
    gap: 12px;
    min-width: 0;
}
.member-identity > div {
    min-width: 0;
    overflow-wrap: anywhere;
}
.member-identity strong {
    display: block;
    font-weight: 600;
    font-size: 14px;
}
.member-identity small {
    display: block;
    font-size: 12px;
    color: var(--muted-foreground);
    margin: 3px 0 8px;
}
.member-avatar {
    display: grid;
    place-items: center;
    width: 36px;
    height: 36px;
    border-radius: 50%;
    background: var(--secondary);
    color: var(--muted-foreground);
    font-size: 12px;
    font-weight: 600;
    flex: none;
}
.role-badge {
    display: inline-block;
    font-size: 12px;
    padding: 2px 7px;
    border: 1px solid var(--border);
    border-radius: 5px;
    color: var(--muted-foreground);
}
.member-saving {
    margin-left: 8px;
    font-size: 12px;
    color: var(--link);
}
.permission-group {
    display: grid;
    min-width: 0;
    align-content: start;
    gap: 8px;
    border: 0;
    padding: 0;
    margin: 0;
}
.permission-group legend {
    font-weight: 600;
    font-size: 13px;
    margin-bottom: 8px;
}
.permission-group small {
    color: var(--text-secondary);
    font-size: 12px;
}
.member-permissions {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 185px), 1fr));
    flex: 1 0 100%;
    gap: var(--form-field-gap);
}
@container (min-width: 940px) {
    .member-identity {
        width: 24%;
    }
    .member-permissions {
        flex-basis: 70%;
    }
}
.admin-access {
    display: flex;
    gap: 7px;
    align-items: center;
    font-size: 12px;
    color: var(--muted-foreground);
}
.team-fields {
    grid-template-columns: 1fr 1fr;
}
.permission-fields {
    margin-top: 24px;
    padding-top: 20px;
    border-top: 1px solid var(--border);
}
.permission-fields legend {
    font-size: 13px;
    font-weight: 600;
    margin-bottom: 12px;
}
.notice {
    padding: 12px 16px;
    border-radius: 8px;
    margin: 0 0 20px;
}
.success {
    color: var(--success);
    background: var(--success-soft);
}
.error {
    color: var(--danger);
    background: var(--danger-soft);
}
.empty {
    padding: 32px;
    color: var(--muted-foreground);
    text-align: center;
}
@media (max-width: 1023px) {
    .form-checkbox {
        min-height: 44px;
    }
}
@media (max-width: 640px) {
    .team-header {
        flex-direction: column;
    }
    .team-fields {
        grid-template-columns: 1fr;
    }
}
</style>
