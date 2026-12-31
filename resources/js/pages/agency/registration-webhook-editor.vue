<script setup lang="ts">
import { ArrowDown, ArrowUp } from '@lucide/vue';
import { Head, Link } from '@inertiajs/vue3';
import { computed, onMounted, onBeforeUnmount, reactive, ref } from 'vue';
import AppStatus from '@/components/AppStatus.vue';
import AgencyPage from '@/components/AgencyPage.vue';
import AgencyFormErrors from '@/components/AgencyFormErrors.vue';
import AppButton from '@/components/AppButton.vue';
import AppNotice from '@/components/AppNotice.vue';
import AppDialog from '@/components/AppDialog.vue';
import { useAppDialog } from '@/composables/useAppDialog';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { webhookRequest, WebhookRequestError } from '@/lib/webhooks';
import { registrationStates } from '@/lib/agencyRegistrations';
import type { RegistrationSnapshot } from '@/lib/agencyRegistrations';

const props = defineProps<{ webhook: RegistrationSnapshot }>();
const snapshot = ref(props.webhook);
const endpoint = `/agencia/cadastros-automaticos/${props.webhook.id}`;
const form = reactive({
    name: props.webhook.name,
    status: props.webhook.status,
    name_path: props.webhook.mappings.name
        ? JSON.stringify(props.webhook.mappings.name)
        : '',
    email_path: props.webhook.mappings.email
        ? JSON.stringify(props.webhook.mappings.email)
        : '',
    id_path: props.webhook.mappings.external_id
        ? JSON.stringify(props.webhook.mappings.external_id)
        : '',
    phone_parts: props.webhook.phone_parts.map((p) => ({
        kind: p.source_path ? 'field' : 'text',
        value: p.source_path ? JSON.stringify(p.source_path) : (p.text ?? ''),
    })),
    condition_enabled: props.webhook.condition !== null,
    condition_path: props.webhook.condition
        ? JSON.stringify(props.webhook.condition.source_path)
        : '',
    condition_type: props.webhook.condition
        ? typeof props.webhook.condition.value
        : 'string',
    condition_value: props.webhook.condition
        ? String(props.webhook.condition.value)
        : '',
});
const payload = ref(props.webhook.sample_payload ?? '');
const busy = ref(false);
const notice = ref('');
const error = ref('');
const errors = ref<Record<string, string>>({});
const simulation = ref<{
    status: string;
    reason?: string;
    action?: string;
    fields?: {
        name: string;
        email: string;
        phone: string;
        external_id: string;
    };
} | null>(null);
const { dialog, confirm, finish } = useAppDialog();
const simulationLabels: Record<string, string> = {
    simulated: 'Simulação válida',
    ignored: 'Evento ignorado pela condição',
    duplicate: 'ID já concluído',
    conflict: 'ID associado a outro e-mail',
    account_unavailable: 'Conta indisponível',
};
const sources = computed(() =>
    snapshot.value.payload_fields.map((field) => ({
        ...field,
        key: JSON.stringify(field.path),
    })),
);
const phoneExpression = computed(() =>
    form.phone_parts
        .map((part) =>
            part.kind === 'text'
                ? part.value
                : `{${sources.value.find((source) => source.key === part.value)?.label ?? 'selecione um campo'}}`,
        )
        .join(''),
);
let interval: ReturnType<typeof setInterval> | undefined;
const abort = new AbortController();
function accept(data: RegistrationSnapshot) {
    const cleanSample = payload.value === (snapshot.value.sample_payload ?? '');
    snapshot.value = data;
    if (cleanSample) payload.value = data.sample_payload ?? '';
}
async function action(callback: () => Promise<void>) {
    if (busy.value) return;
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
function configuration() {
    const path = (value: string) =>
        value ? (JSON.parse(value) as (string | number)[]) : [];
    let condition: {
        source_path: (string | number)[];
        value: string | number | boolean;
    } | null = null;
    if (form.condition_enabled) {
        if (
            form.condition_type === 'number' &&
            (!form.condition_value.trim() ||
                !Number.isFinite(Number(form.condition_value)))
        )
            throw new Error('Informe um número válido para a condição.');
        condition = {
            source_path: path(form.condition_path),
            value:
                form.condition_type === 'number'
                    ? Number(form.condition_value)
                    : form.condition_type === 'boolean'
                      ? form.condition_value === 'true'
                      : form.condition_value,
        };
    }
    return {
        name: form.name,
        status: form.status,
        mappings: {
            name: path(form.name_path),
            email: path(form.email_path),
            external_id: path(form.id_path),
        },
        phone_parts: form.phone_parts.map((part) =>
            part.kind === 'text'
                ? { text: part.value }
                : { source_path: path(part.value) },
        ),
        condition,
    };
}
function save() {
    return action(async () => {
        accept(
            (
                await webhookRequest<{ data: RegistrationSnapshot }>(
                    endpoint,
                    'PUT',
                    configuration(),
                )
            ).data,
        );
        notice.value = 'Configuração salva.';
    });
}
function sample() {
    return action(async () => {
        accept(
            (
                await webhookRequest<{ data: RegistrationSnapshot }>(
                    `${endpoint}/sample`,
                    'POST',
                    { payload: payload.value },
                )
            ).data,
        );
        notice.value = 'Exemplo carregado. Selecione os campos do cadastro.';
    });
}
function capture() {
    return action(async () => {
        accept(
            (
                await webhookRequest<{ data: RegistrationSnapshot }>(
                    `${endpoint}/capture`,
                    'POST',
                )
            ).data,
        );
        notice.value =
            'Aguardando um exemplo por até dez minutos. Nenhum cadastro será criado em Teste.';
    });
}
function simulate() {
    return action(async () => {
        simulation.value = (
            await webhookRequest<{
                data: NonNullable<typeof simulation.value>;
            }>(`${endpoint}/simulate`, 'POST', {
                ...configuration(),
                payload: payload.value,
            })
        ).data;
    });
}
async function rotate() {
    if (
        !(await confirm(
            'A URL atual deixará de funcionar. Atualize a plataforma de origem com a nova URL. Os cadastros e a proteção contra duplicações serão preservados.',
            'Gerar nova URL?',
        ))
    )
        return;
    return action(async () => {
        accept(
            (
                await webhookRequest<{ data: RegistrationSnapshot }>(
                    `${endpoint}/rotate`,
                    'POST',
                )
            ).data,
        );
        notice.value = 'Nova URL gerada.';
    });
}
function clearSample() {
    return action(async () => {
        accept(
            (
                await webhookRequest<{ data: RegistrationSnapshot }>(
                    `${endpoint}/sample`,
                    'DELETE',
                )
            ).data,
        );
        payload.value = '';
        simulation.value = null;
    });
}
function retry(id: number) {
    return action(async () => {
        accept(
            (
                await webhookRequest<{ data: RegistrationSnapshot }>(
                    `${endpoint}/deliveries/${id}/retry`,
                    'POST',
                )
            ).data,
        );
        notice.value = 'Envio encaminhado para nova tentativa.';
    });
}
function move(index: number, delta: number) {
    const target = index + delta;
    if (target < 0 || target >= form.phone_parts.length) return;
    [form.phone_parts[index], form.phone_parts[target]] = [
        form.phone_parts[target],
        form.phone_parts[index],
    ];
}
async function refresh() {
    accept(
        (
            await webhookRequest<{ data: RegistrationSnapshot }>(
                `${endpoint}/snapshot`,
                'GET',
                undefined,
                abort.signal,
            )
        ).data,
    );
}
onMounted(() => {
    interval = setInterval(() => {
        if (busy.value || document.hidden) return;
        if (
            !snapshot.value.capture_until &&
            !snapshot.value.receipts.some((receipt) =>
                ['pending', 'sending'].includes(receipt.delivery?.status ?? ''),
            )
        )
            return;
        void refresh().catch(() => {
            if (!abort.signal.aborted)
                error.value =
                    'Não foi possível atualizar o histórico. Use Atualizar histórico.';
        });
    }, 5000);
});
onBeforeUnmount(() => {
    clearInterval(interval);
    abort.abort();
});
</script>
<template>
    <Head title="Configurar cadastro automático" />
    <AgencyPage
        title="Configurar cadastro automático"
        description="Mapeie um exemplo e simule o resultado antes de ativar os cadastros."
    >
        <template #actions
            ><Link href="/agencia/cadastros-automaticos"
                >Voltar aos webhooks</Link
            ><AppButton :loading="busy" @click="save"
                >Salvar configuração</AppButton
            ></template
        >
        <AppNotice v-if="notice" :key="notice" variant="success">{{
            notice
        }}</AppNotice>
        <AppNotice v-if="error" :key="error" variant="error">{{
            error
        }}</AppNotice>
        <AgencyFormErrors :errors="errors" />
        <fieldset :disabled="busy" class="editor-sections">
            <section class="panel">
                <h2>1. URL e funcionamento</h2>
                <div class="form-fields">
                    <label class="form-field"
                        >Nome do webhook<Input
                            v-model="form.name"
                            maxlength="120"
                    /></label>
                    <label class="form-field"
                        >Situação<select v-model="form.status">
                            <option value="test">Teste</option>
                            <option value="active">Ativo</option>
                            <option value="inactive">Desativado</option>
                        </select></label
                    >
                    <p>
                        <AppStatus
                            :tone="
                                snapshot.status === 'active'
                                    ? 'success'
                                    : 'neutral'
                            "
                            >Situação salva:
                            {{ registrationStates[snapshot.status] }}</AppStatus
                        >
                        <span
                            v-if="form.status !== snapshot.status"
                            class="mt-2 block"
                            >A nova situação só entra em vigor ao salvar.</span
                        >
                        <span class="mt-2 block"
                            >Em Teste ou Desativado, os eventos não criam
                            usuários ou workspaces.</span
                        >
                    </p>
                    <label class="form-field"
                        >URL secreta<Input
                            :model-value="snapshot.url"
                            readonly
                            @focus="
                                ($event.target as HTMLInputElement).select()
                            "
                    /></label>
                    <small
                        >Envie um objeto JSON por chamada. Quem possui esta URL
                        pode solicitar cadastros; compartilhe apenas com a
                        plataforma de origem.</small
                    >
                    <div>
                        <AppButton variant="secondary" @click="rotate"
                            >Gerar nova URL</AppButton
                        >
                    </div>
                    <p v-if="!snapshot.smtp_configured" class="smtp-warning">
                        Configure o SMTP em
                        <Link href="/agencia/configuracoes"
                            >Configurações da agência</Link
                        >
                        antes de ativar.
                    </p>
                </div>
            </section>
            <section class="panel">
                <h2>2. Exemplo recebido</h2>
                <p>
                    Use um exemplo do evento que deve liberar o acesso. A
                    captura e a simulação não geram cadastros.
                </p>
                <label class="form-field"
                    >JSON de exemplo<Textarea
                        v-model="payload"
                        class="font-mono"
                        rows="8"
                        spellcheck="false"
                /></label>
                <div class="row-actions sample-actions">
                    <AppButton
                        variant="secondary"
                        :disabled="snapshot.status !== 'test'"
                        @click="sample"
                        >Carregar exemplo</AppButton
                    ><AppButton
                        variant="secondary"
                        :disabled="snapshot.status !== 'test'"
                        @click="capture"
                        >Aguardar envio de exemplo</AppButton
                    ><AppButton
                        variant="secondary"
                        :disabled="snapshot.status !== 'test'"
                        @click="clearSample"
                        >Apagar exemplo</AppButton
                    >
                </div>
                <p v-if="snapshot.capture_until" role="status">
                    Captura aguardando até
                    {{
                        new Date(snapshot.capture_until).toLocaleTimeString(
                            'pt-BR',
                        )
                    }}.
                </p>
                <p v-if="snapshot.status !== 'test'">
                    Para receber outro exemplo, salve a situação como Teste.
                </p>
            </section>
            <section class="panel">
                <h2>3. Campos do cadastro</h2>
                <p>
                    Mapeie os quatro dados obrigatórios. O ID da operação deve
                    permanecer igual nos reenvios da mesma compra ou inscrição.
                </p>
                <div class="form-fields">
                    <label class="form-field"
                        >Campo do nome<select v-model="form.name_path">
                            <option value="">Selecione um campo</option>
                            <option
                                v-for="source in sources"
                                :key="source.key"
                                :value="source.key"
                            >
                                {{ source.label }}
                            </option>
                        </select></label
                    >
                    <label class="form-field"
                        >Campo do e-mail<select v-model="form.email_path">
                            <option value="">Selecione um campo</option>
                            <option
                                v-for="source in sources"
                                :key="source.key"
                                :value="source.key"
                            >
                                {{ source.label }}
                            </option>
                        </select></label
                    >
                    <label class="form-field"
                        >Campo do ID da operação<select v-model="form.id_path">
                            <option value="">Selecione um campo</option>
                            <option
                                v-for="source in sources"
                                :key="source.key"
                                :value="source.key"
                            >
                                {{ source.label }}
                            </option>
                        </select></label
                    >
                    <div class="form-field">
                        <h3>Composição do WhatsApp</h3>
                        <p>
                            Combine partes fixas, como 55, e campos recebidos. O
                            resultado precisa incluir DDI e DDD.
                        </p>
                        <div
                            v-for="(part, index) in form.phone_parts"
                            :key="index"
                            class="phone-part"
                        >
                            <label
                                v-if="part.kind === 'text'"
                                class="form-field"
                                >Texto fixo {{ index + 1
                                }}<Input
                                    v-model="part.value"
                                    placeholder="55"
                                    maxlength="100"
                            /></label>
                            <label v-else class="form-field"
                                >Campo do WhatsApp {{ index + 1
                                }}<select v-model="part.value">
                                    <option value="">Selecione um campo</option>
                                    <option
                                        v-for="source in sources"
                                        :key="source.key"
                                        :value="source.key"
                                    >
                                        {{ source.label }}
                                    </option>
                                </select></label
                            >
                            <div class="row-actions">
                                <AppButton
                                    variant="secondary"
                                    :disabled="index === 0"
                                    :aria-label="`Mover parte ${index + 1} para cima`"
                                    @click="move(index, -1)"
                                    title="Mover para cima"
                                    ><ArrowUp aria-hidden="true" /></AppButton
                                ><AppButton
                                    variant="secondary"
                                    :disabled="
                                        index === form.phone_parts.length - 1
                                    "
                                    :aria-label="`Mover parte ${index + 1} para baixo`"
                                    @click="move(index, 1)"
                                    title="Mover para baixo"
                                    ><ArrowDown aria-hidden="true" /></AppButton
                                ><AppButton
                                    variant="secondary"
                                    :aria-label="`Remover parte ${index + 1}`"
                                    @click="form.phone_parts.splice(index, 1)"
                                    >Remover</AppButton
                                >
                            </div>
                        </div>
                        <div class="row-actions">
                            <AppButton
                                variant="secondary"
                                @click="
                                    form.phone_parts.push({
                                        kind: 'text',
                                        value: '55',
                                    })
                                "
                                >Adicionar texto fixo</AppButton
                            ><AppButton
                                variant="secondary"
                                @click="
                                    form.phone_parts.push({
                                        kind: 'field',
                                        value: '',
                                    })
                                "
                                >Adicionar campo recebido</AppButton
                            >
                        </div>
                        <output
                            class="phone-preview"
                            aria-label="Expressão do WhatsApp"
                            >{{
                                phoneExpression ||
                                'Adicione as partes do número.'
                            }}</output
                        >
                    </div>
                </div>
            </section>
            <section class="panel">
                <h2>4. Condição de liberação</h2>
                <p>
                    Sem condição, todo cadastro válido será processado quando o
                    webhook estiver ativo.
                </p>
                <label class="row-actions"
                    ><input
                        v-model="form.condition_enabled"
                        type="checkbox"
                    />Exigir condição</label
                >
                <div
                    v-if="form.condition_enabled"
                    class="form-fields sample-actions"
                >
                    <label class="form-field"
                        >Campo da condição<select v-model="form.condition_path">
                            <option value="">Selecione um campo</option>
                            <option
                                v-for="source in sources"
                                :key="source.key"
                                :value="source.key"
                            >
                                {{ source.label }}
                            </option>
                        </select></label
                    >
                    <label class="form-field"
                        >Tipo do valor<select v-model="form.condition_type">
                            <option value="string">Texto</option>
                            <option value="number">Número</option>
                            <option value="boolean">Booleano</option>
                        </select></label
                    >
                    <label class="form-field"
                        >Igual a<select
                            v-if="form.condition_type === 'boolean'"
                            v-model="form.condition_value"
                        >
                            <option value="true">Verdadeiro</option>
                            <option value="false">Falso</option></select
                        ><Input v-else v-model="form.condition_value"
                    /></label>
                </div>
            </section>
            <section class="panel">
                <h2>5. Simulação e histórico</h2>
                <p>
                    Uma conta nova receberá senha temporária por e-mail e deverá
                    trocá-la ao entrar. Uma conta existente receberá apenas o
                    aviso de novo workspace.
                </p>
                <div class="row-actions">
                    <AppButton variant="secondary" @click="simulate"
                        >Simular cadastro</AppButton
                    ><AppButton variant="secondary" @click="action(refresh)"
                        >Atualizar histórico</AppButton
                    >
                </div>
                <div v-if="simulation" class="simulation" role="status">
                    <strong>{{
                        simulationLabels[simulation.status] ?? simulation.status
                    }}</strong>
                    <template v-if="simulation.fields"
                        ><p>
                            {{ simulation.fields.name }} ·
                            {{ simulation.fields.email }}
                        </p>
                        <p>WhatsApp final: {{ simulation.fields.phone }}</p>
                        <p>ID: {{ simulation.fields.external_id }}</p>
                        <p>
                            {{
                                simulation.action ===
                                'new_account_and_workspace'
                                    ? 'Criaria uma conta e um workspace.'
                                    : 'Adicionaria um workspace à conta existente.'
                            }}
                        </p></template
                    >
                    <p>
                        Nenhum cadastro ou envio foi realizado nesta simulação.
                    </p>
                </div>
                <div class="receipts" aria-label="Histórico de cadastros">
                    <article
                        v-for="receipt in snapshot.receipts"
                        :key="receipt.id"
                        class="record"
                    >
                        <div class="record-info">
                            <AppStatus
                                :tone="
                                    receipt.status === 'created'
                                        ? 'success'
                                        : receipt.status === 'error'
                                          ? 'danger'
                                          : 'neutral'
                                "
                                >{{
                                    registrationStates[receipt.status] ??
                                    receipt.status
                                }}</AppStatus
                            ><span>{{
                                new Date(receipt.created_at).toLocaleString(
                                    'pt-BR',
                                )
                            }}</span
                            ><span v-if="receipt.email"
                                >{{ receipt.email }} ·
                                {{ receipt.workspace_name }}</span
                            ><span
                                v-if="receipt.error_code"
                                class="receipt-error"
                                >Código: {{ receipt.error_code }}</span
                            ><span
                                v-for="(messages, field) in receipt.errors ??
                                {}"
                                :key="field"
                                class="receipt-error"
                                >{{ messages.join(' ') }}</span
                            ><span v-if="receipt.delivery"
                                >{{
                                    registrationStates[receipt.delivery.status]
                                }}
                                ·
                                {{ receipt.delivery.attempts }}
                                {{
                                    receipt.delivery.attempts === 1
                                        ? 'tentativa'
                                        : 'tentativas'
                                }}</span
                            >
                        </div>
                        <AppButton
                            v-if="receipt.delivery?.status === 'failed'"
                            variant="secondary"
                            @click="retry(receipt.delivery.id)"
                            >Tentar enviar novamente</AppButton
                        >
                    </article>
                    <p v-if="!snapshot.receipts.length">
                        Nenhum recebimento registrado.
                    </p>
                </div>
            </section>
        </fieldset>
        <AppDialog :dialog="dialog" @resolve="finish" />
    </AgencyPage>
</template>
<style scoped>
.editor-sections {
    border: 0;
    padding: 0;
    min-width: 0;
    display: grid;
    gap: var(--section-gap);
}
.panel p.smtp-warning {
    color: var(--warning);
    background: var(--warning-soft);
    padding: 12px;
    border-radius: var(--radius);
}
.receipts .record-info span.receipt-error {
    color: var(--danger);
}
.sample-actions {
    margin-top: 16px;
}
.phone-part {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    align-items: end;
    gap: 12px;
    margin: 8px 0;
}
.phone-preview,
.simulation {
    display: block;
    border: 1px solid var(--border);
    background: var(--muted);
    padding: 12px;
    border-radius: 8px;
    overflow-wrap: anywhere;
    margin-top: 12px;
}
.receipts {
    margin-top: 20px;
}
@media (max-width: 640px) {
    .phone-part {
        grid-template-columns: minmax(0, 1fr);
    }
}
</style>
