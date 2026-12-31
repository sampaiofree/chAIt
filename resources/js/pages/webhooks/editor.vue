<script setup lang="ts">
import AppNotice from '@/components/AppNotice.vue';
import AppFieldHelp from '@/components/AppFieldHelp.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import {
    computed,
    onBeforeUnmount,
    onMounted,
    reactive,
    ref,
    watch,
} from 'vue';
import {
    Copy,
    Plus,
    Trash2,
    ArrowUp,
    ArrowDown,
    ArrowRight,
    ArrowLeft,
    ListPlus,
    Save,
} from '@lucide/vue';
import WebhookTagActions from '@/components/webhooks/WebhookTagActions.vue';
import AppButton from '@/components/AppButton.vue';
import SettingsLayout from '@/layouts/SettingsLayout.vue';
import AppSelect from '@/components/AppSelect.vue';
import AppFormDialog from '@/components/AppFormDialog.vue';
import AppDialog from '@/components/AppDialog.vue';
import { useAppDialog } from '@/composables/useAppDialog';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import {
    webhookRequest,
    WebhookRequestError,
    receiptStates,
    errorCodes,
} from '@/lib/webhooks';
import type { WebhookSnapshot, WebhookRule } from '@/lib/webhooks';
type Mapping = { source: string; target: string };
type Rule = {
    always: boolean;
    source: string;
    valueType: string;
    expected: string;
    add: number[];
    remove: number[];
    flowId: string;
};
const props = defineProps<{
    workspace: { id: number; name: string };
    webhook: WebhookSnapshot;
    fields: { id: number; name: string; type: string }[];
    tags: { id: number; name: string; color: string }[];
    flows: { id: number; name: string }[];
    inactive_flows: { id: number; name: string }[];
}>();
const flowResultLabels: Record<string, string> = {
    started: 'Fluxo iniciado',
    paused: 'Fluxo não iniciado: automação pausada',
    human: 'Fluxo não iniciado: atendimento humano',
    connection_unavailable: 'Fluxo não iniciado: WhatsApp indisponível',
    flow_unavailable: 'Fluxo não iniciado: fluxo indisponível',
    conversation_unavailable: 'Fluxo não iniciado: conversa indisponível',
    blocked: 'Fluxo não iniciado: automação bloqueada',
};
const endpoint = `/workspaces/${props.workspace.id}/webhooks/${props.webhook.id}`;
const { dialog, confirm, finish } = useAppDialog();
const snapshot = ref(props.webhook);
const form = reactive({
    name: props.webhook.name,
    status: props.webhook.status,
    allowDuringHumanService: props.webhook.allow_during_human_service,
    mappings: props.webhook.mappings.map((m) => ({
        source: JSON.stringify(m.source_path),
        target: `${m.target_kind}:${m.target}`,
    })) as Mapping[],
    rules: props.webhook.tag_rules.map((r) => ({
        always: r.condition === null,
        source: r.condition ? JSON.stringify(r.condition.source_path) : '',
        valueType: r.condition
            ? typeof r.condition.value === 'string'
                ? 'string'
                : typeof r.condition.value === 'boolean'
                  ? 'boolean'
                  : 'number'
            : 'string',
        expected: r.condition ? String(r.condition.value) : '',
        add: [...r.add],
        remove: [...r.remove],
        flowId: r.flow_id ? String(r.flow_id) : '',
    })) as Rule[],
});
const saved = ref(JSON.stringify(form));
const payload = ref(props.webhook.sample_payload || '');
const payloadSaved = ref(payload.value);
const dirty = computed(
    () =>
        JSON.stringify(form) !== saved.value ||
        payload.value !== payloadSaved.value,
);
const busy = ref(false);
const notice = ref('');
const error = ref('');
const pollError = ref('');
const errors = ref<Record<string, string>>({});
const simulation = ref<{
    status: string;
    warnings: { mapping: number; code: string }[];
    native_fields: string[];
    custom_fields: number[];
    tag_actions: Record<string, string>;
    matched_rules: number[];
    flow_id: number | null;
} | null>(null);
const fieldOpen = ref(false);
const fieldForm = useForm({ name: '' });
const working = computed(() => busy.value || fieldForm.processing);
const sources = computed(() =>
    snapshot.value.payload_fields.map((f) => ({
        ...f,
        key: JSON.stringify(f.path),
    })),
);
const conflicts = computed(() => {
    const add = new Set(form.rules.flatMap((r) => r.add));
    return props.tags
        .filter(
            (t) =>
                add.has(t.id) &&
                form.rules.some((r) => r.remove.includes(t.id)),
        )
        .map((t) => t.name);
});
function configuration() {
    return {
        name: form.name,
        status: form.status,
        allow_during_human_service: form.allowDuringHumanService,
        mappings: form.mappings.map((m) => {
            const [kind, target] = m.target.split(':');
            return {
                source_path: m.source ? JSON.parse(m.source) : [],
                target_kind: kind,
                target: kind === 'custom' ? Number(target) : target,
            };
        }),
        tag_rules: form.rules.map((r, i): WebhookRule => {
            if (
                !r.always &&
                r.valueType === 'number' &&
                (!String(r.expected).trim() ||
                    !Number.isFinite(Number(r.expected)))
            )
                throw new WebhookRequestError('Informe um número válido.', {
                    [`tag_rules.${i}.condition.value`]:
                        'Informe um número válido.',
                });
            return {
                condition: r.always
                    ? null
                    : {
                          source_path: r.source ? JSON.parse(r.source) : [],
                          value:
                              r.valueType === 'number'
                                  ? Number(r.expected)
                                  : r.valueType === 'boolean'
                                    ? r.expected === 'true'
                                    : r.expected,
                      },
                add: r.add,
                remove: r.remove,
                flow_id: r.flowId ? Number(r.flowId) : null,
            };
        }),
    };
}
function acceptSnapshot(next: WebhookSnapshot) {
    const untouched = payload.value === payloadSaved.value;
    snapshot.value = next;
    if (untouched) {
        payload.value = next.sample_payload || '';
        payloadSaved.value = payload.value;
    }
}
async function action(callback: () => Promise<void>) {
    if (working.value) return;
    busy.value = true;
    error.value = '';
    errors.value = {};
    notice.value = '';
    try {
        await callback();
    } catch (e) {
        error.value =
            e instanceof Error
                ? e.message
                : 'Não foi possível concluir a ação.';
        if (e instanceof WebhookRequestError) errors.value = e.fields;
    } finally {
        busy.value = false;
    }
}
function save() {
    return action(async () => {
        const result = await webhookRequest<{ data: WebhookSnapshot }>(
            endpoint,
            'PUT',
            configuration(),
        );
        acceptSnapshot(result.data);
        saved.value = JSON.stringify(form);
        notice.value = 'Configuração salva.';
    });
}
function importPayload() {
    return action(async () => {
        const result = await webhookRequest<{ data: WebhookSnapshot }>(
            `${endpoint}/sample`,
            'POST',
            { payload: payload.value },
        );
        payloadSaved.value = payload.value;
        acceptSnapshot(result.data);
        notice.value = 'Estrutura identificada.';
        simulation.value = null;
    });
}
function capture() {
    return action(async () => {
        const result = await webhookRequest<{ data: WebhookSnapshot }>(
            `${endpoint}/capture`,
            'POST',
        );
        acceptSnapshot(result.data);
        notice.value =
            'Envie uma requisição à URL nos próximos dez minutos. Em Ativo, ela também será processada.';
    });
}
async function clearSample() {
    if (
        working.value ||
        !(await confirm(
            'O exemplo será apagado. Os campos detectados e a configuração permanecem.',
            'Apagar exemplo?',
        ))
    )
        return;
    return action(async () => {
        const result = await webhookRequest<{ data: WebhookSnapshot }>(
            `${endpoint}/sample`,
            'DELETE',
        );
        payload.value = '';
        payloadSaved.value = '';
        acceptSnapshot(result.data);
        simulation.value = null;
        notice.value = 'Exemplo apagado.';
    });
}
function simulate() {
    return action(async () => {
        simulation.value = null;
        const result = await webhookRequest<{
            data: NonNullable<typeof simulation.value>;
        }>(`${endpoint}/simulate`, 'POST', {
            ...configuration(),
            payload: payload.value,
        });
        simulation.value = result.data;
        notice.value =
            'Simulação concluída. Nenhum contato, tag ou fluxo foi alterado.';
    });
}
async function copy() {
    try {
        await navigator.clipboard.writeText(snapshot.value.url);
        notice.value = 'URL copiada.';
    } catch {
        error.value = 'Selecione a URL e copie manualmente.';
    }
}
function addMapping() {
    form.mappings.push({
        source: '',
        target: form.mappings.some((m) => m.target === 'native:phone')
            ? 'native:display_name'
            : 'native:phone',
    });
}
function addRule() {
    form.rules.push({
        always: true,
        source: '',
        valueType: 'string',
        expected: '',
        add: [],
        remove: [],
        flowId: '',
    });
}
function moveRule(index: number, offset: number) {
    const [rule] = form.rules.splice(index, 1);
    form.rules.splice(index + offset, 0, rule);
}
function sourceLabel(key: string) {
    return (
        sources.value.find((f) => f.key === key)?.label ||
        'Origem ausente no exemplo'
    );
}
function saveField() {
    if (working.value) return;
    fieldForm.post(`/workspaces/${props.workspace.id}/contact-fields`, {
        preserveState: true,
        preserveScroll: true,
        onSuccess: () => {
            fieldOpen.value = false;
            fieldForm.reset();
            fieldForm.clearErrors();
            notice.value = 'Campo personalizado criado.';
        },
    });
}
watch(fieldOpen, (value) => {
    if (!value) {
        fieldForm.reset();
        fieldForm.clearErrors();
    }
});
let polling: ReturnType<typeof setInterval> | undefined;
let pollingNow = false;
const pollAbort = new AbortController();
async function poll() {
    if (pollingNow || working.value || document.hidden) return;
    pollingNow = true;
    try {
        const result = await webhookRequest<{ data: WebhookSnapshot }>(
            `${endpoint}/snapshot`,
            'GET',
            undefined,
            pollAbort.signal,
        );
        acceptSnapshot(result.data);
        pollError.value = '';
    } catch {
        if (!pollAbort.signal.aborted)
            pollError.value =
                'Não foi possível atualizar os recebimentos. Tentaremos novamente.';
    } finally {
        pollingNow = false;
    }
}
let allowNavigation = false;
const stopGuard = router.on('before', (event) => {
    if (
        allowNavigation ||
        (!dirty.value && !working.value) ||
        event.detail.visit.method !== 'get'
    )
        return;
    event.preventDefault();
    if (working.value) return;
    void confirm(
        'Os dados preenchidos ainda não foram salvos.',
        'Descartar alterações?',
        'danger',
    ).then((ok) => {
        if (ok) {
            allowNavigation = true;
            router.visit(event.detail.visit.url.href);
        }
    });
});
function beforeUnload(event: BeforeUnloadEvent) {
    if (dirty.value || working.value) {
        event.preventDefault();
        event.returnValue = '';
    }
}
onMounted(() => {
    polling = setInterval(() => void poll(), 3000);
    window.addEventListener('beforeunload', beforeUnload);
});
onBeforeUnmount(() => {
    if (polling) clearInterval(polling);
    pollAbort.abort();
    stopGuard();
    window.removeEventListener('beforeunload', beforeUnload);
});
</script>
<template>
    <Head :title="`Webhook — ${snapshot.name}`" />
    <SettingsLayout active="webhooks"
        ><section class="webhook-editor">
            <Link
                :href="`/workspaces/${workspace.id}/webhooks`"
                class="back-link"
                ><ArrowLeft :size="15" aria-hidden="true" /> Voltar aos
                Webhooks</Link
            >
            <form @submit.prevent="save">
                <header>
                    <div>
                        <h1>Configurar Webhook</h1>
                        <p>
                            {{ workspace.name }} · Estado atual:
                            <strong
                                class="status"
                                :class="{
                                    active: snapshot.status === 'active',
                                }"
                                >{{
                                    snapshot.status === 'active'
                                        ? 'Ativo'
                                        : 'Teste'
                                }}</strong
                            >
                        </p>
                    </div>
                    <AppButton type="submit" :disabled="working"
                        ><Save :size="16" aria-hidden="true" />{{
                            busy ? 'Aguarde…' : 'Salvar alterações'
                        }}</AppButton
                    >
                </header>
                <div class="header-fields">
                    <label
                        >Nome do Webhook<Input
                            v-model="form.name"
                            required
                            maxlength="120"
                            :disabled="working"
                            :aria-invalid="Boolean(errors.name)"
                            aria-describedby="webhook-name-error"
                        /><span
                            v-if="errors.name"
                            id="webhook-name-error"
                            class="form-error"
                            >{{ errors.name }}</span
                        ></label
                    ><label
                        >Estado ao salvar<AppSelect
                            v-model="form.status"
                            aria-label="Estado ao salvar"
                            :disabled="working"
                            ><option value="test">Teste</option>
                            <option value="active">Ativo</option></AppSelect
                        ><small
                            >Em Teste, requisições não alteram contatos nem
                            tags.</small
                        ></label
                    >
                </div>
                <AppNotice v-if="notice" :key="notice" variant="success">{{
                    notice
                }}</AppNotice>
                <AppNotice v-if="error" :key="error" variant="error">
                    <p>{{ error }}</p>
                    <p v-for="(message, key) in errors" :key="key">
                        {{ message }}
                    </p>
                </AppNotice>
                <fieldset :disabled="working">
                    <section class="section service">
                        <label class="checkbox">
                            <input
                                v-model="form.allowDuringHumanService"
                                type="checkbox"
                                role="switch"
                                aria-describedby="human-service-help"
                            />
                            Executar durante atendimento humano
                        </label>
                        <p id="human-service-help">
                            O fluxo pode iniciar mesmo quando um atendente
                            estiver conversando com o contato.
                        </p>
                        <span
                            v-if="errors.allow_during_human_service"
                            class="form-error"
                            >{{ errors.allow_during_human_service }}</span
                        >
                    </section>
                    <section class="section">
                        <h2><span class="step">1</span> URL do Webhook</h2>
                        <p>
                            Cole esta URL na plataforma de origem e mantenha-a
                            em sigilo. Qualquer pessoa com a URL pode enviar
                            dados.
                        </p>
                        <div class="url-row">
                            <Input
                                :model-value="snapshot.url"
                                readonly
                                aria-label="URL do Webhook"
                            /><AppButton variant="secondary" @click="copy"
                                ><Copy :size="16" />Copiar URL</AppButton
                            >
                        </div>
                    </section>
                    <section class="section">
                        <h2>
                            <span class="step">2</span> Dados recebidos
                            (Payload)
                        </h2>
                        <p>
                            Capture uma requisição da plataforma ou cole um JSON
                            de exemplo com os dados de um contato. Para listas,
                            escolha um item pela posição.
                        </p>
                        <div class="actions">
                            <AppButton variant="secondary" @click="capture"
                                >Capturar automaticamente</AppButton
                            ><AppButton
                                variant="ghost"
                                :disabled="!snapshot.sample_payload"
                                @click="clearSample"
                                >Apagar exemplo</AppButton
                            >
                        </div>
                        <p v-if="snapshot.capture_until" role="status">
                            Aguardando requisição até
                            {{
                                new Date(
                                    snapshot.capture_until,
                                ).toLocaleTimeString('pt-BR')
                            }}.
                        </p>
                        <p v-if="!snapshot.sample_received_at">
                            Nenhuma requisição recebida ou exemplo salvo.
                        </p>
                        <label
                            >JSON de exemplo<Textarea
                                v-model="payload"
                                class="font-mono"
                                rows="8"
                                placeholder='{"cliente":{"telefone":"5527999999999"}}'
                                spellcheck="false"
                        /></label>
                        <AppFieldHelp label="Ajuda">
                            O último exemplo fica armazenado até ser substituído
                            ou apagado.
                        </AppFieldHelp>
                        <div class="actions">
                            <AppButton
                                variant="secondary"
                                :disabled="!payload.trim()"
                                @click="importPayload"
                                >Identificar campos</AppButton
                            ><AppButton
                                variant="secondary"
                                :disabled="!payload.trim()"
                                @click="simulate"
                                >Simular sem alterar dados</AppButton
                            >
                        </div>
                        <details v-if="sources.length">
                            <summary>
                                {{ sources.length }}
                                {{
                                    sources.length === 1
                                        ? 'campo identificado'
                                        : 'campos identificados'
                                }}
                            </summary>
                            <ul>
                                <li v-for="source in sources" :key="source.key">
                                    <code>{{ source.label }}</code>
                                    <small>({{ source.type }})</small>
                                </li>
                            </ul>
                        </details>
                        <div v-if="simulation" class="preview" role="status">
                            <strong>Simulado — sem alterações no CRM</strong>
                            <dl class="simulation-summary">
                                <div>
                                    <dt>Campos opcionais válidos</dt>
                                    <dd>
                                        {{
                                            simulation.native_fields.length +
                                            simulation.custom_fields.length
                                        }}
                                    </dd>
                                </div>
                                <div>
                                    <dt>Regras atendidas</dt>
                                    <dd>
                                        {{ simulation.matched_rules.length }}
                                    </dd>
                                </div>
                                <div>
                                    <dt>Ações de tags</dt>
                                    <dd>
                                        {{
                                            Object.keys(simulation.tag_actions)
                                                .length
                                        }}
                                    </dd>
                                </div>
                            </dl>
                            <p v-if="simulation.flow_id">
                                Fluxo selecionado:
                                {{
                                    flows.find(
                                        (f) => f.id === simulation?.flow_id,
                                    )?.name || 'Fluxo indisponível'
                                }}.
                            </p>
                            <p
                                v-for="warning in simulation.warnings"
                                :key="warning.mapping"
                            >
                                Mapeamento {{ warning.mapping + 1 }}: valor
                                inválido ou incompatível. O contato mantém o
                                valor atual.
                            </p>
                        </div>
                    </section>
                    <section class="section">
                        <h2><span class="step">3</span> Campos do contato</h2>
                        <p>
                            Ligue cada campo recebido ao campo do contato que
                            deseja preencher. Para ativar o Webhook, mapeie
                            <strong>Telefone WhatsApp</strong> com o DDI e o
                            número completo.
                        </p>
                        <p v-if="errors.mappings" class="form-error">
                            {{ errors.mappings }}
                        </p>
                        <p v-if="!form.mappings.length">
                            Adicione o primeiro mapeamento para escolher a
                            origem do telefone.
                        </p>
                        <div
                            v-for="(mapping, index) in form.mappings"
                            :key="index"
                            class="mapping"
                        >
                            <label :for="`source-${index}`"
                                >Origem {{ index + 1
                                }}<AppSelect
                                    :id="`source-${index}`"
                                    v-model="mapping.source"
                                    :aria-label="`Origem ${index + 1}`"
                                    :aria-invalid="
                                        Boolean(
                                            errors[
                                                `mappings.${index}.source_path`
                                            ],
                                        )
                                    "
                                    :aria-describedby="`source-error-${index}`"
                                    ><option value="">
                                        Selecione um campo recebido
                                    </option>
                                    <option
                                        v-if="
                                            mapping.source &&
                                            !sources.some(
                                                (s) => s.key === mapping.source,
                                            )
                                        "
                                        :value="mapping.source"
                                    >
                                        {{ sourceLabel(mapping.source) }}
                                    </option>
                                    <option
                                        v-for="source in sources"
                                        :key="source.key"
                                        :value="source.key"
                                    >
                                        {{ source.label }}
                                    </option></AppSelect
                                ><span
                                    v-if="
                                        errors[`mappings.${index}.source_path`]
                                    "
                                    :id="`source-error-${index}`"
                                    class="form-error"
                                    >{{
                                        errors[`mappings.${index}.source_path`]
                                    }}</span
                                ><small
                                    v-else-if="
                                        mapping.source &&
                                        !sources.some(
                                            (s) => s.key === mapping.source,
                                        )
                                    "
                                    >Origem ausente no exemplo atual.</small
                                ></label
                            >
                            <ArrowRight
                                class="mapping-arrow"
                                :size="16"
                                aria-hidden="true"
                            />
                            <label :for="`target-${index}`"
                                >Destino {{ index + 1
                                }}<AppSelect
                                    :id="`target-${index}`"
                                    v-model="mapping.target"
                                    :aria-label="`Destino ${index + 1}`"
                                    :aria-invalid="
                                        Boolean(
                                            errors[`mappings.${index}.target`],
                                        )
                                    "
                                    :aria-describedby="`target-error-${index}`"
                                    ><option value="native:phone">
                                        Telefone WhatsApp (obrigatório)
                                    </option>
                                    <option value="native:display_name">
                                        Nome
                                    </option>
                                    <option value="native:email">E-mail</option>
                                    <option value="native:cpf">CPF</option>
                                    <option
                                        v-for="field in fields"
                                        :key="field.id"
                                        :value="`custom:${field.id}`"
                                    >
                                        {{ field.name }} (personalizado)
                                    </option></AppSelect
                                ><span
                                    v-if="errors[`mappings.${index}.target`]"
                                    :id="`target-error-${index}`"
                                    class="form-error"
                                    >{{
                                        errors[`mappings.${index}.target`]
                                    }}</span
                                ></label
                            ><AppButton
                                variant="ghost"
                                :aria-label="`Remover mapeamento ${index + 1}`"
                                :title="`Remover mapeamento ${index + 1}`"
                                @click="form.mappings.splice(index, 1)"
                                ><Trash2 :size="18"
                            /></AppButton>
                        </div>
                        <div class="actions mapping-actions">
                            <AppButton variant="secondary" @click="addMapping">
                                <Plus :size="16" aria-hidden="true" />Adicionar
                                mapeamento
                            </AppButton>
                            <AppButton
                                variant="secondary"
                                class="create-field"
                                @click="fieldOpen = true"
                            >
                                <ListPlus :size="16" aria-hidden="true" />Criar
                                campo personalizado
                            </AppButton>
                        </div>
                        <small v-if="form.mappings.length">
                            Se um campo opcional vier vazio ou não for enviado,
                            o contato mantém o valor atual.
                        </small>
                    </section>
                    <section class="section">
                        <h2><span class="step">4</span> Tags e condições</h2>
                        <p>
                            As regras são avaliadas de cima para baixo. Só o
                            primeiro fluxo que atender às condições será
                            iniciado.
                        </p>
                        <AppNotice v-if="conflicts.length" variant="warning">
                            Ações opostas para {{ conflicts.join(', ') }}.
                            Quando ambas ocorrerem, a última regra prevalece.
                        </AppNotice>
                        <p v-if="!form.rules.length">
                            Adicione uma regra para alterar tags ou iniciar um
                            fluxo.
                        </p>
                        <article
                            v-for="(rule, index) in form.rules"
                            :key="index"
                            class="rule"
                            :aria-labelledby="`rule-${index}`"
                        >
                            <div class="rule-header">
                                <h3 :id="`rule-${index}`">
                                    Regra {{ index + 1 }}
                                </h3>
                                <div class="actions">
                                    <AppButton
                                        variant="ghost"
                                        :disabled="index === 0"
                                        :aria-label="`Mover regra ${index + 1} para cima`"
                                        title="Mover para cima"
                                        @click="moveRule(index, -1)"
                                        ><ArrowUp :size="16" /></AppButton
                                    ><AppButton
                                        variant="ghost"
                                        :disabled="
                                            index === form.rules.length - 1
                                        "
                                        :aria-label="`Mover regra ${index + 1} para baixo`"
                                        title="Mover para baixo"
                                        @click="moveRule(index, 1)"
                                        ><ArrowDown :size="16" /></AppButton
                                    ><AppButton
                                        variant="ghost"
                                        :aria-label="`Remover regra ${index + 1}`"
                                        title="Remover regra"
                                        @click="form.rules.splice(index, 1)"
                                        ><Trash2 :size="16"
                                    /></AppButton>
                                </div>
                            </div>
                            <div class="rule-condition">
                                <h4>Quando executar</h4>
                                <label class="checkbox"
                                    ><input
                                        v-model="rule.always"
                                        type="checkbox"
                                    />Executar sempre</label
                                >
                                <small v-if="rule.always"
                                    >Desmarque para definir uma condição com os
                                    dados recebidos.</small
                                >
                                <div v-else class="condition">
                                    <label
                                        >Campo recebido<AppSelect
                                            v-model="rule.source"
                                            aria-label="Campo recebido"
                                            ><option value="">
                                                Selecione um campo
                                            </option>
                                            <option
                                                v-if="
                                                    rule.source &&
                                                    !sources.some(
                                                        (s) =>
                                                            s.key ===
                                                            rule.source,
                                                    )
                                                "
                                                :value="rule.source"
                                            >
                                                Origem ausente no exemplo
                                            </option>
                                            <option
                                                v-for="source in sources"
                                                :key="source.key"
                                                :value="source.key"
                                            >
                                                {{ source.label }}
                                            </option></AppSelect
                                        ><span
                                            v-if="
                                                errors[
                                                    `tag_rules.${index}.condition.source_path`
                                                ]
                                            "
                                            class="form-error"
                                            >{{
                                                errors[
                                                    `tag_rules.${index}.condition.source_path`
                                                ]
                                            }}</span
                                        ></label
                                    ><span class="operator">é igual a</span
                                    ><label
                                        >Tipo do valor<AppSelect
                                            v-model="rule.valueType"
                                            @change="
                                                rule.expected =
                                                    rule.valueType === 'boolean'
                                                        ? 'true'
                                                        : ''
                                            "
                                            ><option value="string">
                                                Texto
                                            </option>
                                            <option value="number">
                                                Número
                                            </option>
                                            <option value="boolean">
                                                Booleano
                                            </option></AppSelect
                                        ></label
                                    ><label
                                        >Valor esperado<AppSelect
                                            v-if="rule.valueType === 'boolean'"
                                            v-model="rule.expected"
                                            ><option value="true">true</option>
                                            <option value="false">
                                                false
                                            </option></AppSelect
                                        ><Input
                                            v-else
                                            v-model="rule.expected"
                                            :type="
                                                rule.valueType === 'number'
                                                    ? 'number'
                                                    : 'text'
                                            "
                                            step="any"
                                        /><span
                                            v-if="
                                                errors[
                                                    `tag_rules.${index}.condition.value`
                                                ]
                                            "
                                            class="form-error"
                                            >{{
                                                errors[
                                                    `tag_rules.${index}.condition.value`
                                                ]
                                            }}</span
                                        ></label
                                    >
                                </div>
                                <small v-if="!rule.always"
                                    >A comparação diferencia maiúsculas de
                                    minúsculas e considera o tipo do
                                    valor.</small
                                >
                            </div>
                            <h4>Ações da regra</h4>
                            <div class="rule-actions">
                                <WebhookTagActions
                                    v-model:add="rule.add"
                                    v-model:remove="rule.remove"
                                    :tags="tags"
                                    :disabled="working"
                                >
                                    <span
                                        v-if="errors[`tag_rules.${index}.add`]"
                                        class="form-error"
                                        >{{
                                            errors[`tag_rules.${index}.add`]
                                        }}</span
                                    >
                                    <span
                                        v-if="
                                            errors[`tag_rules.${index}.remove`]
                                        "
                                        class="form-error"
                                        >{{
                                            errors[`tag_rules.${index}.remove`]
                                        }}</span
                                    >
                                </WebhookTagActions>
                                <label
                                    >Executar fluxo<AppSelect
                                        v-model="rule.flowId"
                                        aria-label="Executar fluxo"
                                    >
                                        <option value="">Nenhum fluxo</option>
                                        <option
                                            v-if="
                                                rule.flowId &&
                                                !flows.some(
                                                    (flow) =>
                                                        String(flow.id) ===
                                                        rule.flowId,
                                                )
                                            "
                                            :value="rule.flowId"
                                            disabled
                                        >
                                            {{
                                                inactive_flows.find(
                                                    (f) =>
                                                        String(f.id) ===
                                                        rule.flowId,
                                                )?.name || 'Fluxo indisponível'
                                            }}
                                            (inativo)
                                        </option>
                                        <option
                                            v-for="flow in flows"
                                            :key="flow.id"
                                            :value="String(flow.id)"
                                        >
                                            {{ flow.name }}
                                        </option> </AppSelect
                                    ><span
                                        v-if="
                                            errors[`tag_rules.${index}.flow_id`]
                                        "
                                        class="form-error"
                                        >{{
                                            errors[`tag_rules.${index}.flow_id`]
                                        }}</span
                                    ></label
                                >
                            </div>
                        </article>
                        <AppButton variant="secondary" @click="addRule"
                            ><Plus :size="16" />Adicionar regra</AppButton
                        >
                    </section>
                </fieldset>
            </form>
            <details class="receipts">
                <summary>Últimos recebimentos e simulações</summary>
                <AppNotice v-if="pollError" :key="pollError" variant="error">{{
                    pollError
                }}</AppNotice>
                <p v-if="!snapshot.receipts.length">
                    Nenhum recebimento registrado.
                </p>
                <article v-for="receipt in snapshot.receipts" :key="receipt.id">
                    <strong>{{
                        receiptStates[receipt.status] || receipt.status
                    }}</strong
                    ><time>{{
                        new Date(receipt.created_at).toLocaleString('pt-BR')
                    }}</time
                    ><span>{{ receipt.duration_ms }} ms</span>
                    <p v-if="receipt.error_code">
                        {{
                            errorCodes[receipt.error_code] ||
                            'Falha de processamento'
                        }}
                    </p>
                    <p v-if="receipt.flow_result">
                        {{
                            flowResultLabels[receipt.flow_result.status] ||
                            'Fluxo não iniciado'
                        }}
                        —
                        {{
                            flows.find(
                                (flow) =>
                                    flow.id === receipt.flow_result?.flow_id,
                            )?.name || `Fluxo #${receipt.flow_result.flow_id}`
                        }}.
                    </p>
                    <p v-if="receipt.warnings?.length">
                        {{ receipt.warnings.length }} campo(s) opcional(is)
                        ignorado(s) por valor inválido.
                    </p>
                </article>
            </details>
            <AppFormDialog
                v-model:open="fieldOpen"
                title="Criar campo personalizado"
                :busy="fieldForm.processing"
                :dirty="fieldForm.isDirty"
                v-slot="{ close }"
                ><form @submit.prevent="saveField">
                    <div class="form-field">
                        <label for="new-field-name">Nome do campo</label
                        ><Input
                            id="new-field-name"
                            v-model="fieldForm.name"
                            required
                            maxlength="100"
                            :aria-invalid="Boolean(fieldForm.errors.name)"
                            aria-describedby="field-name-error"
                        />
                        <p
                            v-if="fieldForm.errors.name"
                            id="field-name-error"
                            class="form-error"
                        >
                            {{ fieldForm.errors.name }}
                        </p>
                        <small
                            >O novo campo será do tipo texto. Depois de criá-lo,
                            selecione-o em Destino.</small
                        >
                    </div>
                    <div class="form-actions">
                        <AppButton
                            variant="secondary"
                            :disabled="fieldForm.processing"
                            @click="close()"
                            >Cancelar</AppButton
                        ><AppButton
                            type="submit"
                            :disabled="fieldForm.processing"
                            >Criar campo</AppButton
                        >
                    </div>
                </form></AppFormDialog
            >
            <AppDialog :dialog="dialog" @resolve="finish" /></section
    ></SettingsLayout>
</template>
<style scoped>
.webhook-editor {
    width: 100%;
    margin: 0 auto;
    padding: 0;
    min-width: 0;
}
.back-link {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    font-size: 13px;
    color: var(--muted-foreground);
    margin-bottom: 16px;
}
.back-link:hover {
    text-decoration: underline;
}
header,
.rule-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    flex-wrap: wrap;
    margin-bottom: 20px;
}
h1 {
    font-size: 24px;
    font-weight: 600;
    margin-bottom: 8px;
}
.status {
    display: inline-flex;
    padding: 2px 10px;
    border-radius: 999px;
    font-size: 12px;
    font-weight: 600;
    background: var(--warning-soft);
    color: var(--warning);
}
.status.active {
    background: var(--success-soft);
    color: var(--success);
}
h2 {
    display: flex;
    align-items: center;
    gap: 10px;
    font-size: 18px;
    font-weight: 600;
    margin-bottom: 8px;
}
.step {
    display: grid;
    place-items: center;
    width: 28px;
    height: 28px;
    flex: none;
    background: var(--accent);
    color: var(--accent-foreground);
    border-radius: 50%;
    font-size: 14px;
}
h3,
h4 {
    font-weight: 600;
    font-size: 14px;
}
h4 {
    margin-bottom: 12px;
}
p,
small {
    color: var(--muted-foreground);
    font-size: 14px;
    line-height: 1.6;
    overflow-wrap: anywhere;
}
small {
    font-size: 12px;
}
.header-fields {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
    gap: var(--form-field-gap);
}
label {
    font-weight: 500;
    display: grid;
    gap: var(--form-label-gap);
    font-size: 13px;
    min-width: 0;
    align-content: start;
}
fieldset {
    min-width: 0;
}
.section {
    background: var(--card);
    border: 1px solid var(--border);
    border-radius: var(--radius-card);
    padding: var(--card-padding);
    margin-top: var(--section-gap);
    min-width: 0;
}
.section > p {
    margin-bottom: 16px;
}
.section.service > p {
    margin: 4px 0 0 26px;
    font-size: 13px;
}
.url-row,
.actions {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: var(--form-button-gap);
}
.url-row > input {
    flex: 1;
    min-width: 200px;
}
.actions {
    margin: 12px 0;
}
.mapping {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto minmax(0, 1fr) auto;
    align-items: start;
    gap: 12px;
    margin: 16px 0;
}
.mapping-arrow {
    margin-top: calc(28px + var(--control-height) / 2 - 8px);
    color: var(--muted-foreground);
}
.mapping-actions {
    margin-bottom: 8px;
}
.create-field {
    color: var(--link);
    background: var(--accent);
    border-color: color-mix(in srgb, var(--link) 45%, transparent);
}
.create-field:hover {
    border-color: var(--link);
    background: color-mix(in srgb, var(--link) 10%, var(--accent));
}
.mapping > button {
    margin-top: 26px;
}
.rule {
    border: 1px solid var(--border);
    border-radius: var(--radius);
    padding: 20px;
    margin: 16px 0;
}
.rule-header {
    background: var(--muted);
    border-radius: var(--radius) var(--radius) 0 0;
    margin: -20px -20px 16px;
    padding: 6px 8px 6px 20px;
}
.rule-condition {
    border-bottom: 1px solid var(--border);
    padding-bottom: 16px;
    margin-bottom: 16px;
}
.rule-condition small {
    display: block;
    margin-top: 8px;
}
.rule-header .actions {
    margin: 0;
}
.checkbox {
    display: flex;
    align-items: center;
    gap: 8px;
}
.checkbox input {
    width: 18px;
    height: 18px;
    accent-color: var(--primary);
}
.condition {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto minmax(0, 0.7fr) minmax(0, 1fr);
    gap: 12px;
    margin-top: 16px;
}
.operator {
    margin-top: 28px;
    line-height: var(--control-height);
    font-size: 13px;
}
.rule-actions {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: var(--form-field-gap);
}
details {
    margin-top: 16px;
    min-width: 0;
}
summary {
    cursor: pointer;
    font-size: 14px;
    font-weight: 500;
}
ul {
    padding-left: 20px;
    margin-top: 12px;
}
li {
    font-size: 12px;
    overflow-wrap: anywhere;
}
code {
    white-space: pre-wrap;
}
.preview {
    padding: 16px;
    border-radius: var(--radius);
    background: var(--secondary);
    margin-top: 16px;
    font-size: 14px;
}
.simulation-summary {
    display: flex;
    flex-wrap: wrap;
    gap: 8px 24px;
    margin-top: 8px;
}
.simulation-summary > div {
    display: flex;
    gap: 8px;
    color: var(--text-secondary);
}
.simulation-summary dd {
    font-weight: 600;
    color: var(--foreground);
}
.form-error {
    color: var(--danger);
}
.receipts {
    padding: 20px;
    border: 1px solid var(--border);
    border-radius: var(--radius);
    margin-top: 24px;
}
.receipts article {
    padding: 12px 0;
    border-bottom: 1px solid var(--border);
    font-size: 13px;
    display: flex;
    gap: 12px;
    flex-wrap: wrap;
}
.receipts article p {
    width: 100%;
    font-size: 12px;
}
@media (max-width: 768px) {
    .webhook-editor {
        padding: 0;
    }
    .header-fields,
    .rule-actions,
    .condition {
        grid-template-columns: minmax(0, 1fr);
    }
    .operator {
        margin: 0;
        line-height: 1.5;
    }
}
@media (max-width: 640px) {
    .mapping {
        grid-template-columns: minmax(0, 1fr) auto;
    }
    .mapping-arrow {
        display: none;
    }
    .mapping label:last-of-type {
        grid-column: 1 / -1;
    }
    .mapping + .mapping {
        border-top: 1px solid var(--border);
        padding-top: 16px;
    }
    .mapping > button {
        grid-column: 2;
        grid-row: 1;
    }
    .section > .actions > button,
    .section > button,
    header > button,
    .url-row > button {
        width: 100%;
        white-space: normal;
        height: auto;
    }
    .url-row > input {
        min-width: 0;
        flex-basis: 100%;
    }
    .rule {
        padding: 16px;
    }
    .rule-header {
        margin: -16px -16px 16px;
        padding-left: 16px;
        gap: 4px;
    }
    .rule-header .actions {
        gap: 0;
    }
}
</style>
