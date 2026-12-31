<script setup lang="ts">
import AppNotice from '@/components/AppNotice.vue';
import WebhookSearchSelect from '@/components/webhooks/WebhookSearchSelect.vue';
import { matchesQuery } from '@/components/webhooks/search';
import type { WebhookOption } from '@/components/webhooks/search';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import {
    computed,
    nextTick,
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
    Search,
    FlaskConical,
    Radio,
    ScanSearch,
    CircleCheck,
    CircleAlert,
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
const settingsChanged = computed(() => JSON.stringify(form) !== saved.value);
const exampleChanged = computed(() => payload.value !== payloadSaved.value);
const dirty = computed(() => settingsChanged.value || exampleChanged.value);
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
const tagRule = ref<Rule | null>(null);
const tagForm = useForm({ name: '', color: '#16a34a' });
const working = computed(
    () => busy.value || fieldForm.processing || tagForm.processing,
);
const steps = [
    { id: 'url', name: 'URL' },
    { id: 'payload', name: 'Dados recebidos' },
    { id: 'mappings', name: 'Campos do contato' },
    { id: 'rules', name: 'Tags e condições' },
];
const typeLabels: Record<string, string> = {
    string: 'Texto',
    number: 'Número',
    boolean: 'Booleano',
    null: 'Nulo',
};
const fieldQuery = ref('');
const browsing = ref(false);
const sources = computed(() =>
    snapshot.value.payload_fields.map((field) => ({
        value: JSON.stringify(field.path),
        label: field.label,
        detail: typeLabels[field.type] ?? field.type,
        type: field.type,
    })),
);
const sourceByKey = computed(
    () => new Map(sources.value.map((source) => [source.value, source])),
);
const matchingSources = computed(() => {
    const matches = matchesQuery(fieldQuery.value);
    return sources.value.filter((source) => matches(source.label));
});
const targets = computed<WebhookOption[]>(() => [
    {
        value: 'native:phone',
        label: 'Telefone WhatsApp',
        detail: 'Obrigatório',
    },
    { value: 'native:display_name', label: 'Nome' },
    { value: 'native:email', label: 'E-mail' },
    { value: 'native:cpf', label: 'CPF' },
    ...props.fields.map((field) => ({
        value: 'custom:' + field.id,
        label: field.name,
        detail: 'Personalizado',
    })),
]);
const flowOptions = computed(() =>
    props.flows.map((flow) => ({ value: String(flow.id), label: flow.name })),
);
const phoneMapped = computed(() =>
    form.mappings.some(
        (mapping) =>
            mapping.target === 'native:phone' &&
            sourceByKey.value.has(mapping.source),
    ),
);
const noSources =
    'Identifique os campos de um exemplo no passo 2 para ver as opções.';
function missingSource(key: string) {
    if (!key || sourceByKey.value.has(key)) return;
    const path: (string | number)[] = JSON.parse(key);
    return path
        .map((part, i) =>
            typeof part === 'number' ? `[${part}]` : (i ? '.' : '') + part,
        )
        .join('');
}
function sourceHint(key: string) {
    const missing = missingSource(key);
    if (missing)
        return `“${missing}” não aparece neste exemplo. Confira a origem ou use um exemplo mais completo.`;
}
function targetHint(mapping: Mapping, index: number) {
    const other = form.mappings.findIndex((m) => m.target === mapping.target);
    if (other < index)
        return `Destino já usado no mapeamento ${other + 1}. Escolha outro campo.`;
    if (!targets.value.some((option) => option.value === mapping.target))
        return 'Este campo não está mais disponível. Escolha outro destino.';
}
function conditionHint(rule: Rule) {
    const source = sourceByKey.value.get(rule.source);
    if (source && source.type !== 'null' && source.type !== rule.valueType) {
        return `No exemplo, este campo é do tipo ${source.detail}. Selecione o mesmo tipo para comparar.`;
    }
    return sourceHint(rule.source);
}
function goTo(id: string, block: ScrollLogicalPosition = 'start') {
    const element = document.getElementById(id);
    element?.focus({ preventScroll: true });
    element?.scrollIntoView({ block });
}
function jumpToStep(event: Event) {
    const select = event.target as HTMLSelectElement;
    goTo(select.value);
    select.value = '';
}
watch([form, payload], () => {
    simulation.value = null;
});
const errorDetails = computed(() =>
    [...new Set(Object.values(errors.value))].filter(
        (message) => message !== error.value,
    ),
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
        if (e instanceof WebhookRequestError) {
            errors.value = e.fields;
            await nextTick();
            const first = document.querySelector<HTMLElement>(
                '.webhook-editor form [aria-invalid="true"], .webhook-editor form .form-error',
            );
            first?.scrollIntoView({ block: 'center' });
        }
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
        notice.value = exampleChanged.value
            ? 'Configuração salva. Para salvar o exemplo, clique em Identificar campos.'
            : 'Configuração salva.';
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
        fieldQuery.value = '';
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
        await nextTick();
        goTo('simulation');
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
function addMapping(source = '') {
    form.mappings.push({
        source,
        target: form.mappings.some((m) => m.target === 'native:phone')
            ? 'native:display_name'
            : 'native:phone',
    });
    const id = (source ? 'target-' : 'source-') + (form.mappings.length - 1);
    nextTick(() => goTo(id, 'center'));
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
    nextTick(() => goTo(`rule-${form.rules.length - 1}`, 'center'));
}
function moveRule(index: number, offset: number) {
    const [rule] = form.rules.splice(index, 1);
    form.rules.splice(index + offset, 0, rule);
}
function openTag(rule: Rule, name: string) {
    tagForm.defaults({ name, color: '#16a34a' });
    tagForm.reset();
    tagForm.clearErrors();
    if (name.length > 100)
        tagForm.setError('name', 'O nome deve ter até 100 caracteres.');
    tagRule.value = rule;
}
function saveTag() {
    const rule = tagRule.value;
    const name = tagForm.name.trim();
    if (working.value || !rule || !name) return;
    tagForm.post(`/workspaces/${props.workspace.id}/tags`, {
        preserveState: true,
        preserveScroll: true,
        onSuccess: () => {
            tagRule.value = null;
            const tag = props.tags.find((item) => item.name === name);
            if (!tag) {
                notice.value = 'Tag criada. Selecione-a em Tags do contato.';
                return;
            }
            rule.add.push(tag.id);
            notice.value =
                'Tag criada e adicionada à regra. Salve o Webhook para aplicar a alteração.';
        },
    });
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
            notice.value =
                'Campo criado. Pesquise pelo nome em Destino para usá-lo.';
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
                </header>
                <div class="editor-toolbar">
                    <nav aria-label="Etapas do Webhook" class="step-links">
                        <button
                            v-for="(step, index) in steps"
                            :key="step.id"
                            type="button"
                            @click="goTo(step.id)"
                        >
                            <span>{{ index + 1 }}</span
                            >{{ step.name }}
                        </button>
                    </nav>
                    <div class="step-jump">
                        <AppSelect
                            model-value=""
                            aria-label="Ir para etapa"
                            @change="jumpToStep"
                        >
                            <option value="" disabled>Etapas</option>
                            <option
                                v-for="(step, index) in steps"
                                :key="step.id"
                                :value="step.id"
                            >
                                {{ index + 1 }}. {{ step.name }}
                            </option>
                        </AppSelect>
                    </div>
                    <div class="editor-commands">
                        <AppButton
                            variant="secondary"
                            aria-label="Simular sem alterar dados"
                            :disabled="working || !payload.trim()"
                            @click="simulate"
                        >
                            <FlaskConical
                                :size="16"
                                aria-hidden="true"
                            />Simular
                        </AppButton>
                        <AppButton
                            type="submit"
                            aria-label="Salvar alterações"
                            :disabled="working"
                        >
                            <Save :size="16" aria-hidden="true" />{{
                                busy ? 'Aguarde…' : 'Salvar'
                            }}<span
                                v-if="settingsChanged"
                                class="unsaved"
                                title="Alterações não salvas"
                            />
                        </AppButton>
                    </div>
                    <div v-if="dirty" class="pending" aria-live="polite">
                        <span v-if="settingsChanged"
                            >Alterações não salvas</span
                        >
                        <button
                            v-if="exampleChanged"
                            type="button"
                            @click="goTo('payload')"
                        >
                            Exemplo alterado · Identifique os campos
                        </button>
                    </div>
                </div>
                <div class="section general">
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
                            ><small>{{
                                form.status === 'active'
                                    ? 'Ao salvar, novos eventos poderão atualizar contatos, alterar tags e iniciar fluxos.'
                                    : 'Em Teste, os eventos só atualizam o exemplo. O CRM permanece igual.'
                            }}</small></label
                        >
                    </div>
                    <div class="service">
                        <label class="checkbox">
                            <input
                                v-model="form.allowDuringHumanService"
                                :disabled="working"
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
                    </div>
                </div>
                <AppNotice v-if="notice" :key="notice" variant="success">{{
                    notice
                }}</AppNotice>
                <AppNotice v-if="error" :key="error" variant="error">
                    <p>{{ error }}</p>
                    <p v-for="message in errorDetails" :key="message">
                        {{ message }}
                    </p>
                </AppNotice>
                <fieldset :disabled="working">
                    <section id="url" tabindex="-1" class="section">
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
                    <section id="payload" tabindex="-1" class="section">
                        <h2>
                            <span class="step">2</span> Dados recebidos
                            (Payload)
                        </h2>
                        <p>
                            Capture um evento da plataforma ou cole o JSON de um
                            contato. Inclua no exemplo todos os campos que
                            pretende mapear ou usar em condições.
                        </p>
                        <div class="capture-row">
                            <AppButton variant="secondary" @click="capture"
                                ><Radio :size="16" aria-hidden="true" />Capturar
                                automaticamente</AppButton
                            >
                            <small v-if="snapshot.sample_received_at"
                                >Último exemplo em
                                {{
                                    new Date(
                                        snapshot.sample_received_at,
                                    ).toLocaleString('pt-BR')
                                }}</small
                            >
                            <small v-else
                                >Após clicar, envie um evento para a URL do
                                passo 1 em até 10 minutos.</small
                            >
                        </div>
                        <p
                            v-if="snapshot.capture_until"
                            class="capture-info"
                            role="status"
                        >
                            Aguardando requisição até
                            {{
                                new Date(
                                    snapshot.capture_until,
                                ).toLocaleTimeString('pt-BR')
                            }}.
                            {{
                                snapshot.status === 'active'
                                    ? 'O Webhook está ativo e também processará o evento.'
                                    : 'Em Teste, os dados do contato serão preservados.'
                            }}
                        </p>
                        <label for="sample">JSON de exemplo</label>
                        <Textarea
                            id="sample"
                            v-model="payload"
                            class="sample font-mono"
                            rows="7"
                            aria-describedby="sample-help"
                            placeholder='{"cliente":{"telefone":"5527999999999"}}'
                            spellcheck="false"
                        />
                        <div class="actions sample-actions">
                            <AppButton
                                variant="secondary"
                                :disabled="!payload.trim()"
                                @click="importPayload"
                            >
                                <ScanSearch
                                    :size="16"
                                    aria-hidden="true"
                                />Identificar campos
                            </AppButton>
                            <AppButton
                                v-if="snapshot.sample_payload"
                                variant="ghost"
                                @click="clearSample"
                                ><Trash2 :size="16" aria-hidden="true" />Apagar
                                exemplo</AppButton
                            >
                        </div>
                        <small id="sample-help"
                            >“Identificar campos” salva o exemplo e atualiza as
                            opções dos passos 3 e 4. Você pode apagar o exemplo
                            depois, sem perder os campos.</small
                        >
                        <details
                            v-if="sources.length"
                            class="field-browser"
                            @toggle="
                                browsing = ($event.target as HTMLDetailsElement)
                                    .open
                            "
                        >
                            <summary>
                                {{ sources.length }}
                                {{
                                    sources.length === 1
                                        ? 'campo identificado'
                                        : 'campos identificados'
                                }}
                                · Pesquisar e mapear
                            </summary>
                            <template v-if="browsing"
                                ><div class="relative my-3">
                                    <Search
                                        class="absolute top-1/2 left-3 -translate-y-1/2 text-muted-foreground"
                                        aria-hidden="true"
                                        :size="16"
                                    />
                                    <Input
                                        v-model="fieldQuery"
                                        type="search"
                                        aria-label="Pesquisar campos identificados"
                                        placeholder="Pesquisar por nome ou caminho"
                                        class="pl-9"
                                        @keydown.enter.prevent
                                    />
                                </div>
                                <ul
                                    v-if="matchingSources.length"
                                    class="source-list"
                                >
                                    <li
                                        v-for="source in matchingSources"
                                        :key="source.value"
                                    >
                                        <code>{{ source.label }}</code
                                        ><small>{{ source.detail }}</small>
                                        <button
                                            type="button"
                                            :aria-label="`Mapear ${source.label}`"
                                            @click="addMapping(source.value)"
                                        >
                                            + Mapear
                                        </button>
                                    </li>
                                </ul>
                                <p v-else>
                                    Nenhum campo encontrado. Tente outro nome ou
                                    caminho.
                                </p>
                            </template>
                        </details>
                        <div
                            v-if="simulation"
                            id="simulation"
                            tabindex="-1"
                            class="preview"
                            role="status"
                        >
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
                            <p v-if="simulation.matched_rules.length">
                                {{
                                    simulation.matched_rules
                                        .map((i) => 'Regra ' + (i + 1))
                                        .join(' · ')
                                }}
                            </p>
                            <div
                                v-if="
                                    Object.keys(simulation.tag_actions).length
                                "
                                class="simulated-tags"
                            >
                                <span
                                    v-for="(
                                        operation, id
                                    ) in simulation.tag_actions"
                                    :key="id"
                                    :class="operation"
                                >
                                    {{
                                        operation === 'add'
                                            ? 'Adicionar'
                                            : 'Remover'
                                    }}
                                    {{
                                        tags.find((t) => t.id === Number(id))
                                            ?.name ?? 'Tag #' + id
                                    }}
                                </span>
                            </div>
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
                    <section id="mappings" tabindex="-1" class="section">
                        <h2><span class="step">3</span> Campos do contato</h2>
                        <p>
                            Pesquise pelo nome ou caminho do campo recebido e
                            escolha onde salvar o valor no contato. Em listas, a
                            posição do item é fixa.
                        </p>
                        <div
                            class="phone-state"
                            :class="{ mapped: phoneMapped }"
                        >
                            <component
                                :is="phoneMapped ? CircleCheck : CircleAlert"
                                :size="16"
                                aria-hidden="true"
                            />
                            {{
                                phoneMapped
                                    ? 'Telefone WhatsApp mapeado'
                                    : 'Para ativar, mapeie o Telefone WhatsApp'
                            }}
                            · Use o número completo com DDI.
                        </div>
                        <button
                            v-if="!sources.length || exampleChanged"
                            class="inline-link"
                            type="button"
                            @click="goTo('payload')"
                        >
                            {{
                                exampleChanged
                                    ? 'Atualize os campos do exemplo no passo 2'
                                    : 'Identifique os campos no passo 2 para começar'
                            }}
                            <ArrowRight :size="14" aria-hidden="true" />
                        </button>
                        <p v-if="errors.mappings" class="form-error">
                            {{ errors.mappings }}
                        </p>
                        <div
                            v-for="(mapping, index) in form.mappings"
                            :key="index"
                            class="mapping"
                        >
                            <WebhookSearchSelect
                                :id="`source-${index}`"
                                v-model="mapping.source"
                                :label="`Origem ${index + 1}`"
                                :options="sources"
                                placeholder="Pesquisar campo recebido"
                                clearable
                                :disabled="working"
                                :empty="noSources"
                                :unavailable="missingSource(mapping.source)"
                                :hint="sourceHint(mapping.source)"
                                :error="errors[`mappings.${index}.source_path`]"
                            />
                            <ArrowRight
                                class="mapping-arrow"
                                :size="16"
                                aria-hidden="true"
                            />
                            <WebhookSearchSelect
                                :id="`target-${index}`"
                                v-model="mapping.target"
                                :label="`Destino ${index + 1}`"
                                :options="targets"
                                placeholder="Pesquisar campo do contato"
                                :disabled="working"
                                unavailable="Campo indisponível"
                                :hint="targetHint(mapping, index)"
                                :error="errors[`mappings.${index}.target`]"
                            />
                            <AppButton
                                variant="ghost"
                                size="icon"
                                :aria-label="`Remover mapeamento ${index + 1}`"
                                :title="`Remover mapeamento ${index + 1}`"
                                @click="form.mappings.splice(index, 1)"
                                ><Trash2 :size="18"
                            /></AppButton>
                        </div>
                        <div class="actions mapping-actions">
                            <AppButton
                                variant="secondary"
                                @click="addMapping()"
                            >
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
                    <section id="rules" tabindex="-1" class="section">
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
                                <h3 :id="`rule-${index}`" tabindex="-1">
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
                                    <WebhookSearchSelect
                                        :id="`condition-${index}`"
                                        label="Campo recebido"
                                        v-model="rule.source"
                                        :options="sources"
                                        :disabled="working"
                                        placeholder="Pesquisar campo"
                                        clearable
                                        :empty="noSources"
                                        :unavailable="
                                            missingSource(rule.source)
                                        "
                                        :hint="conditionHint(rule)"
                                        :error="
                                            errors[
                                                `tag_rules.${index}.condition.source_path`
                                            ]
                                        "
                                    />
                                    <span class="operator">é igual a</span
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
                                    @create="openTag(rule, $event)"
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
                                <WebhookSearchSelect
                                    :id="`flow-${index}`"
                                    label="Executar fluxo"
                                    v-model="rule.flowId"
                                    :options="flowOptions"
                                    :disabled="working"
                                    placeholder="Nenhum fluxo"
                                    clearable
                                    empty="Nenhum fluxo ativo e publicado."
                                    :unavailable="
                                        (inactive_flows.find(
                                            (f) => String(f.id) === rule.flowId,
                                        )?.name || 'Fluxo indisponível') +
                                        ' (inativo)'
                                    "
                                    :error="
                                        errors[`tag_rules.${index}.flow_id`]
                                    "
                                />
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
                        {{ receipt.warnings.length }}
                        {{
                            receipt.warnings.length === 1
                                ? 'campo opcional ignorado'
                                : 'campos opcionais ignorados'
                        }}
                        por valor inválido.
                    </p>
                </article>
            </details>
            <AppFormDialog
                :open="Boolean(tagRule)"
                title="Criar tag"
                description="A tag ficará disponível no workspace imediatamente. Salve o Webhook para aplicar a regra."
                :busy="tagForm.processing"
                :dirty="tagForm.isDirty"
                @update:open="!$event && (tagRule = null)"
                v-slot="{ close }"
            >
                <form @submit.prevent="saveTag">
                    <fieldset
                        class="form-fields"
                        :disabled="tagForm.processing"
                    >
                        <div class="form-field">
                            <label for="webhook-tag-name">Nome da tag</label>
                            <Input
                                id="webhook-tag-name"
                                v-model="tagForm.name"
                                required
                                maxlength="100"
                                placeholder="Ex.: Cliente VIP"
                                :aria-invalid="Boolean(tagForm.errors.name)"
                                :aria-describedby="
                                    tagForm.errors.name
                                        ? 'webhook-tag-name-error'
                                        : undefined
                                "
                                @input="tagForm.clearErrors('name')"
                            />
                            <span
                                v-if="tagForm.errors.name"
                                id="webhook-tag-name-error"
                                class="form-error"
                                role="alert"
                                >{{ tagForm.errors.name }}</span
                            >
                        </div>
                        <div class="form-field">
                            <label for="webhook-tag-color">Cor da tag</label>
                            <div class="flex min-w-0 items-center gap-3">
                                <input
                                    id="webhook-tag-color"
                                    v-model="tagForm.color"
                                    type="color"
                                    :aria-describedby="
                                        tagForm.errors.color
                                            ? 'webhook-tag-color-error'
                                            : undefined
                                    "
                                    class="size-11 shrink-0 cursor-pointer rounded-lg border border-input p-1"
                                    :aria-invalid="
                                        Boolean(tagForm.errors.color)
                                    "
                                />
                                <span
                                    class="inline-flex min-w-0 items-center gap-2 rounded-full border bg-muted px-3 py-1.5 text-[13px] wrap-anywhere"
                                >
                                    <span
                                        class="size-2 shrink-0 rounded-full"
                                        :style="{
                                            backgroundColor: tagForm.color,
                                        }"
                                    />
                                    {{ tagForm.name.trim() || 'Prévia da tag' }}
                                </span>
                            </div>
                            <span
                                v-if="tagForm.errors.color"
                                id="webhook-tag-color-error"
                                class="form-error"
                                role="alert"
                                >{{ tagForm.errors.color }}</span
                            >
                        </div>
                    </fieldset>
                    <div class="form-actions">
                        <AppButton
                            variant="secondary"
                            :disabled="tagForm.processing"
                            @click="close()"
                            >Cancelar</AppButton
                        >
                        <AppButton
                            type="submit"
                            :disabled="
                                !tagForm.name.trim() ||
                                tagForm.name.length > 100
                            "
                            :loading="tagForm.processing"
                            >Criar e adicionar</AppButton
                        >
                    </div>
                </form>
            </AppFormDialog>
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
/* Keep the shared notifications clear of this editor's sticky commands. */
:global(body:has(.webhook-editor) > .app-notifications) {
    top: auto;
    bottom: 24px;
    max-height: 36dvh;
}
@media (max-width: 1023px) {
    :global(body:has(.webhook-editor) > .app-notifications) {
        bottom: calc(76px + env(safe-area-inset-bottom));
    }
}
.capture-info {
    color: var(--accent-foreground);
    background: var(--accent);
    padding: 12px;
    border-radius: var(--radius);
}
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
.service > p {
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
        position: relative;
        grid-template-columns: minmax(0, 1fr);
    }
    .mapping > div:first-child :deep(label) {
        display: flex;
        align-items: center;
        min-height: 40px;
    }
    .mapping-arrow {
        display: none;
    }
    .mapping + .mapping {
        border-top: 1px solid var(--border);
        padding-top: 16px;
    }
    .mapping > button {
        position: absolute;
        top: 0;
        right: 0;
        margin: 0;
    }
    .mapping + .mapping > button {
        top: 16px;
    }

    .mapping-actions > button,
    .section > button:not(.inline-link),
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
.editor-toolbar {
    position: sticky;
    top: 0;
    z-index: 8;
    display: flex;
    flex-wrap: wrap;
    gap: 6px 12px;
    align-items: center;
    justify-content: space-between;
    padding: 10px 12px;
    background: var(--card);
    border: 1px solid var(--border);
    border-radius: var(--radius-card);
    box-shadow: 0 2px 6px rgb(15 23 42 / 5%);
}
.step-links,
.step-links button,
.editor-commands,
.capture-row,
.phone-state,
.inline-link,
.pending,
.simulated-tags {
    display: flex;
    align-items: center;
    gap: 8px;
}
.step-links button,
.inline-link {
    font-weight: 500;
    font-size: 13px;
    color: var(--text-secondary);
    border-radius: var(--radius);
    min-height: var(--control-height);
    padding: 0 10px;
}
.step-links button:hover {
    background: var(--accent);
    color: var(--link);
}
.step-links span {
    display: grid;
    place-items: center;
    width: 22px;
    height: 22px;
    background: var(--accent);
    border-radius: 50%;
    color: var(--link);
    font-size: 12px;
}
.step-jump {
    display: none;
    min-width: 0;
}
.pending {
    width: 100%;
    justify-content: flex-end;
    flex-wrap: wrap;
    color: var(--warning);
    font-size: 12px;
    gap: 2px 16px;
}
.pending button,
.inline-link {
    color: var(--link);
    text-decoration: underline;
    text-underline-offset: 3px;
}
.inline-link {
    padding: 0;
    text-align: left;
}
.unsaved {
    width: 6px;
    height: 6px;
    border-radius: 50%;
    background: currentColor;
}
.section,
.preview,
.mapping :deep(input),
.rule :deep(input),
.sample {
    scroll-margin-top: 120px;
}
.section[tabindex]:focus,
.preview:focus {
    outline: none;
}
.general {
    margin-top: 16px;
}
.service {
    border-top: 1px solid var(--border);
    margin-top: 16px;
    padding-top: 16px;
}
.capture-row {
    flex-wrap: wrap;
    gap: 10px 16px;
    margin-bottom: 16px;
}
.sample {
    margin-top: 8px;
    field-sizing: fixed;
    height: 180px;
    max-height: 50vh;
    resize: vertical;
    font-size: 14px;
    line-height: 1.6;
}
.sample-actions > :first-child {
    color: var(--link);
    border-color: var(--link);
}
.field-browser {
    border-top: 1px solid var(--border);
    padding-top: 16px;
}
.field-browser summary {
    color: var(--link);
}
.source-list {
    max-height: 300px;
    overflow: auto;
    overscroll-behavior: contain;
}
.source-list li {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto auto;
    align-items: center;
    gap: 12px;
    padding: 4px;
    font-size: 13px;
}
.source-list li + li {
    border-top: 1px solid var(--border);
}
.source-list button {
    color: var(--link);
    font-weight: 500;
    min-height: var(--control-height);
    padding-inline: 8px;
    border-radius: var(--radius);
}
.source-list button:hover {
    background: var(--accent);
}
.source-list code {
    overflow-wrap: anywhere;
}
.phone-state {
    font-size: 13px;
    color: var(--text-secondary);
    padding: 10px 12px;
    border-radius: var(--radius);
    background: var(--muted);
}
.phone-state svg {
    flex: none;
    color: var(--warning);
}
.phone-state.mapped svg {
    color: var(--success);
}
.simulated-tags {
    margin-top: 8px;
    flex-wrap: wrap;
    font-size: 13px;
}
.simulated-tags span {
    border-radius: 999px;
    padding: 4px 10px;
    overflow-wrap: anywhere;
}
.simulated-tags .add {
    color: var(--success);
    background: var(--success-soft);
}
.simulated-tags .remove {
    color: var(--danger);
    background: var(--danger-soft);
}
@container (max-width: 990px) {
    .step-links {
        display: none;
    }
    .step-jump {
        display: block;
        flex: 1;
        max-width: 220px;
    }
}
@media (max-width: 640px) {
    .editor-toolbar {
        padding: 8px;
        column-gap: 6px;
    }
    .editor-commands {
        gap: 6px;
    }
    .editor-commands > button {
        padding-inline: 9px;
        gap: 5px;
        font-size: 13px;
    }
    .step-jump :deep(select) {
        padding-left: 8px;
        padding-right: 24px;
        font-size: 14px;
    }
    .pending {
        justify-content: flex-start;
    }
    .capture-row > button {
        width: 100%;
    }
    .sample-actions > button {
        flex: 1;
        white-space: normal;
        height: auto;
    }
    .source-list li {
        gap: 6px;
    }
    .sample {
        font-size: 16px;
    }
}
@media (max-width: 380px) {
    .editor-commands :deep(svg) {
        display: none;
    }
    .editor-commands > button {
        padding-inline: 7px;
    }
}
</style>
