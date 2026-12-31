<script setup lang="ts">
import { usePrivacy } from '@/composables/usePrivacy';
import { Button } from '@/components/ui/button';
import AppNotice from '@/components/AppNotice.vue';
import AutomationNavigation from '@/components/AutomationNavigation.vue';
import AppIconButton from '@/components/AppIconButton.vue';
import { ChevronUp, ChevronDown, Plus } from '@lucide/vue';
import { Input } from '@/components/ui/input';
import AppSelect from '@/components/AppSelect.vue';
import AppButton from '@/components/AppButton.vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import { ref } from 'vue';

const { phone: privatePhone } = usePrivacy();
const page = usePage<{
    isAdmin: boolean;
    currentWorkspace: { id: number } | null;
}>();
type FlowOption = { id: number; name: string; is_active: boolean };
type Keyword = {
    term: string;
    operator: 'exact' | 'prefix' | 'contains';
    flow_id: number;
    interrupt_active: boolean;
};
const props = defineProps<{
    workspace: { id: number; name: string };
    connection: { id: number; phone: string | null; status: string } | null;
    flows: FlowOption[];
    inactive_flows: { id: number; name: string }[];
    settings: {
        welcome_flow_id: number | null;
        default_flow_id: number | null;
    } | null;
    keywords: Keyword[];
}>();
const welcome = ref<number | null>(props.settings?.welcome_flow_id || null);
const fallback = ref<number | null>(props.settings?.default_flow_id || null);
const rules = ref<Keyword[]>(
    props.keywords.map((rule) => ({
        term: rule.term,
        operator: rule.operator,
        flow_id: Number(rule.flow_id),
        interrupt_active: Boolean(rule.interrupt_active),
    })),
);
const busy = ref(false);
const notice = ref('');
const connectionLabels: Record<string, string> = {
    connected: 'Conectado',
    connecting: 'Aguardando leitura do QR Code',
    disconnected: 'Desconectado',
    hibernated: 'Pausado',
};
function addRule() {
    rules.value.push({
        term: '',
        operator: 'exact',
        flow_id: props.flows[0]?.id || 0,
        interrupt_active: false,
    });
}
function move(index: number, direction: number) {
    const next = index + direction;
    if (next < 0 || next >= rules.value.length) return;
    [rules.value[index], rules.value[next]] = [
        rules.value[next],
        rules.value[index],
    ];
}
async function save() {
    busy.value = true;
    notice.value = '';
    try {
        const response = await fetch(
            `/workspaces/${props.workspace.id}/flow-triggers`,
            {
                method: 'PUT',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN':
                        document.querySelector<HTMLMetaElement>(
                            'meta[name="csrf-token"]',
                        )?.content || '',
                },
                body: JSON.stringify({
                    welcome_flow_id: welcome.value,
                    default_flow_id: fallback.value,
                    keywords: rules.value,
                }),
            },
        );
        const result = await response.json();
        if (!response.ok)
            throw new Error(
                result.message ||
                    Object.values(result.errors || {})
                        .flat()
                        .join(' ') ||
                    'Não foi possível salvar os gatilhos.',
            );
        notice.value = 'Configurações salvas.';
    } catch (error) {
        notice.value =
            error instanceof Error ? error.message : 'Falha ao salvar.';
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <Head title="Gatilhos de fluxos" />
    <main class="triggers-page">
        <AutomationNavigation :workspace-id="workspace.id" active="keywords" />
        <header>
            <Link :href="`/workspaces/${workspace.id}/flows`">‹ Fluxos</Link>
            <small>
                {{ workspace.name }}
                <template v-if="connection">
                    · {{ privatePhone(connection.phone, 'WhatsApp') }} ·
                    {{
                        connectionLabels[connection.status] ?? connection.status
                    }}
                </template>
            </small>
            <h1>Gatilhos de entrada</h1>
            <p v-if="connection">
                Escolha quais fluxos ativos podem iniciar por esta conexão.
            </p>
        </header>
        <section v-if="!connection">
            <h2>Conecte o WhatsApp para configurar os gatilhos</h2>
            <p v-if="page.props.currentWorkspace?.id !== workspace.id">
                Selecione o workspace {{ workspace.name }} antes de configurar o
                WhatsApp.
            </p>
            <Button v-else-if="page.props.isAdmin" as-child class="mt-3">
                <Link href="/settings/whatsapp">Conectar WhatsApp</Link>
            </Button>
            <p v-else>
                Peça ao administrador do workspace para conectar o WhatsApp.
            </p>
        </section>
        <section v-else>
            <h2>Primeiro contato</h2>
            <p>
                As palavras-chave têm prioridade. Se nenhuma regra se aplicar ao
                primeiro contato, o sistema usa o fluxo de boas-vindas. Se ele
                estiver desativado, usa a resposta padrão, quando disponível.
            </p>
            <p v-if="!flows.length" class="flow-hint">
                Nenhum fluxo ativo. Abra o editor em
                <Link :href="`/workspaces/${workspace.id}/flows`">Fluxos</Link>
                e clique em “Ativar” para disponibilizar o fluxo aqui.
            </p>
            <label
                >Boas-vindas<AppSelect v-model="welcome">
                    <option :value="null">Desativado</option>
                    <option
                        v-for="flow in inactive_flows.filter(
                            (f) => f.id === welcome,
                        )"
                        :key="flow.id"
                        :value="flow.id"
                        disabled
                    >
                        {{ flow.name }} (inativo)
                    </option>
                    <option
                        v-for="flow in flows"
                        :key="flow.id"
                        :value="flow.id"
                    >
                        {{ flow.name }}{{ flow.is_active ? '' : ' (inativo)' }}
                    </option>
                </AppSelect></label
            ><label
                >Resposta padrão<AppSelect v-model="fallback">
                    <option :value="null">Desativado</option>
                    <option
                        v-for="flow in inactive_flows.filter(
                            (f) => f.id === fallback,
                        )"
                        :key="flow.id"
                        :value="flow.id"
                        disabled
                    >
                        {{ flow.name }} (inativo)
                    </option>
                    <option
                        v-for="flow in flows"
                        :key="flow.id"
                        :value="flow.id"
                    >
                        {{ flow.name }}{{ flow.is_active ? '' : ' (inativo)' }}
                    </option>
                </AppSelect></label
            >
        </section>
        <section v-if="connection">
            <h2>Palavras-chave</h2>
            <p>
                As regras são avaliadas de cima para baixo. A primeira que
                atender às condições inicia o fluxo.
            </p>
            <article
                v-for="(rule, index) in rules"
                :key="index"
                class="rule"
                :aria-labelledby="`rule-${index}`"
            >
                <div class="order">
                    <h3 :id="`rule-${index}`">Regra {{ index + 1 }}</h3>
                    <AppIconButton
                        :disabled="index === 0"
                        @click="move(index, -1)"
                        label="Mover para cima"
                        ><ChevronUp :size="16" /></AppIconButton
                    ><AppIconButton
                        :disabled="index === rules.length - 1"
                        @click="move(index, 1)"
                        label="Mover para baixo"
                        ><ChevronDown :size="16"
                    /></AppIconButton>
                </div>
                <label
                    >Expressão<Input
                        v-model="rule.term"
                        placeholder="Ex.: preço" /></label
                ><label
                    >Correspondência<AppSelect v-model="rule.operator">
                        <option value="exact">É igual a</option>
                        <option value="prefix">Começa com</option>
                        <option value="contains">Contém</option>
                    </AppSelect></label
                ><label
                    >Fluxo<AppSelect v-model.number="rule.flow_id">
                        <option
                            v-for="flow in inactive_flows.filter(
                                (f) => f.id === rule.flow_id,
                            )"
                            :key="flow.id"
                            :value="flow.id"
                            disabled
                        >
                            {{ flow.name }} (inativo)
                        </option>
                        <option
                            v-for="flow in flows"
                            :key="flow.id"
                            :value="flow.id"
                        >
                            {{ flow.name
                            }}{{ flow.is_active ? '' : ' (inativo)' }}
                        </option>
                    </AppSelect></label
                ><label class="interrupt"
                    ><input v-model="rule.interrupt_active" type="checkbox" />
                    Interromper fluxo ativo</label
                ><AppButton
                    class="remove"
                    variant="danger"
                    @click="rules.splice(index, 1)"
                >
                    Remover
                </AppButton>
            </article>
            <AppButton @click="addRule" variant="secondary">
                <Plus :size="16" />Adicionar palavra-chave
            </AppButton>
        </section>
        <footer v-if="connection">
            <AppNotice
                v-if="notice"
                :key="notice"
                :variant="
                    notice === 'Configurações salvas.' ? 'success' : 'error'
                "
                >{{ notice }}</AppNotice
            >
            <AppButton :disabled="busy" @click="save" variant="primary">
                {{ busy ? 'Salvando…' : 'Salvar gatilhos' }}
            </AppButton>
        </footer>
    </main>
</template>

<style scoped>
* {
    box-sizing: border-box;
}
.triggers-page {
    width: 100%;
    min-width: 0;
    margin: 0 auto;
    padding: var(--page-block-padding) var(--page-gutter);
    color: var(--foreground);
    font-family: var(--font-sans), sans-serif;
}
.triggers-page header {
    margin-bottom: var(--section-gap);
}
.triggers-page a:not([data-slot='button']) {
    color: var(--link);
    text-decoration: underline;
    text-underline-offset: 3px;
}
.triggers-page header small {
    display: block;
    margin-top: 20px;
    color: var(--muted-foreground);
    font-size: 12px;
    overflow-wrap: anywhere;
}
.triggers-page h1 {
    margin: 8px 0;
    font-size: 24px;
    font-weight: 600;
}
.triggers-page h2 {
    margin: 0 0 8px;
    font-size: 16px;
    font-weight: 600;
}
.triggers-page p {
    color: var(--text-secondary);
    font-size: 14px;
    line-height: 1.6;
}
.triggers-page .flow-hint {
    margin-top: var(--form-field-gap);
    padding: 12px;
    border-radius: var(--radius);
    background: var(--muted);
}
.triggers-page section {
    margin: var(--section-gap) 0;
    padding: var(--card-padding);
    border: 1px solid var(--border);
    border-radius: var(--radius-card);
    background: var(--card);
}
.triggers-page label {
    display: grid;
    gap: var(--form-label-gap);
    margin: var(--form-field-gap) 0;
    color: var(--foreground);
    font-size: 13px;
    font-weight: 500;
}
.triggers-page input[type='checkbox'] {
    width: 18px;
    height: 18px;
    flex: none;
    accent-color: var(--primary);
}
.triggers-page section > [data-slot='button'] {
    max-width: 100%;
    white-space: normal;
    height: auto;
    min-height: var(--control-height);
}
.rule {
    display: grid;
    grid-template-columns: auto repeat(3, minmax(0, 1fr)) auto auto;
    align-items: end;
    gap: var(--form-button-gap);
    margin-top: var(--form-field-gap);
    padding: var(--form-field-gap) 0;
    border-top: 1px solid var(--border);
}
.order {
    display: grid;
    grid-template-columns: auto auto;
    gap: var(--form-label-gap);
}
.order h3 {
    grid-column: 1 / -1;
    font-size: 13px;
    font-weight: 600;
}
.rule label {
    min-width: 0;
    margin: 0;
}
.rule .interrupt {
    min-height: var(--control-height);
    display: flex;
    align-items: center;
    gap: 8px;
    cursor: pointer;
}

footer {
    display: flex;
    flex-wrap: wrap;
    margin-top: var(--form-actions-space);
    justify-content: flex-end;
    align-items: center;
    gap: var(--form-button-gap);
}
footer p {
    margin-right: auto;
}
@container (max-width: 1020px) {
    .rule {
        grid-template-columns: repeat(3, minmax(0, 1fr));
    }
    .order {
        display: flex;
        align-items: center;
        grid-column: 1 / -1;
    }
    .order h3 {
        margin-right: auto;
    }
    .rule .interrupt {
        grid-column: 1 / 3;
    }
    .rule .remove {
        grid-column: 3;
        justify-self: end;
    }
}
@container (max-width: 700px) {
    .rule {
        grid-template-columns: minmax(0, 1fr);
    }
    .rule .interrupt,
    .rule .remove {
        grid-column: auto;
    }
    .rule .remove {
        justify-self: stretch;
    }
    .triggers-page input:not([type='checkbox']) {
        font-size: 16px;
    }
}
</style>
