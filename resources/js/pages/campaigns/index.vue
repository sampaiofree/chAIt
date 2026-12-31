<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import AppButton from '@/components/AppButton.vue';
import LeadFilter from '@/components/LeadFilter.vue';
import { Input } from '@/components/ui/input';
import { emptyLeadFilters, type LeadFilterCatalog } from '@/lib/leadFilters';
import { sequenceRequest } from '@/lib/sequences';
import { campaignStates } from '@/lib/campaigns';
import { usePrivacy } from '@/composables/usePrivacy';
import '@/../css/campaigns.css';
const props = defineProps<{
    workspace: { id: number; name: string; timezone: string };
    campaigns: {
        data: {
            id: number;
            name: string;
            status: string;
            scheduled_at: string;
            leads_count: number;
            started_count: number;
            processed_count: number;
            flow: { name: string } | null;
            flow_id: number;
        }[];
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    flows: { id: number; name: string }[];
    catalog: LeadFilterCatalog;
    enabled: boolean;
}>();
const { name: privateName } = usePrivacy();
const root = `/workspaces/${props.workspace.id}/campaigns`;
const open = ref(false),
    previewBusy = ref(false),
    previewError = ref('');
const preview = ref<{
    total: number;
    data: { id: number; display_name: string }[];
    current_page: number;
    last_page: number;
} | null>(null);
const form = useForm({
    name: '',
    flow_id: '',
    confirmation_key: crypto.randomUUID(),
    filters: emptyLeadFilters(),
    interval_min_seconds: 30,
    interval_max_seconds: 90,
    window_start: '07:00',
    window_end: '21:00',
    interrupt_active_flow: false,
    scheduled_at: '',
    confirm_audience: false,
    confirm_all: false,
});
const scheduled = ref(false);
const all = computed(
    () =>
        !form.filters.search &&
        !form.filters.tag_ids?.length &&
        !form.filters.untagged &&
        (!form.filters.attendance || form.filters.attendance === 'all') &&
        (!form.filters.window_24h || form.filters.window_24h === 'all') &&
        !form.filters.from &&
        !form.filters.to &&
        !form.filters.criteria?.length,
);
const estimate = computed(() =>
    Math.ceil(
        (Math.max(0, (preview.value?.total || 0) - 1) *
            (Number(form.interval_min_seconds) +
                Number(form.interval_max_seconds))) /
            120,
    ),
);
let previewRequest = 0;
watch(
    () => form.filters,
    () => {
        previewRequest++;
        preview.value = null;
        form.confirm_audience = false;
        form.confirm_all = false;
    },
    { deep: true },
);
watch(scheduled, () => (form.scheduled_at = ''));
async function loadPreview(page = 1) {
    const request = ++previewRequest;
    previewBusy.value = true;
    previewError.value = '';
    try {
        const result = await sequenceRequest<{
            leads: NonNullable<typeof preview.value>;
        }>(`${root}/preview?page=${page}`, 'POST', { filters: form.filters });
        if (request === previewRequest) preview.value = result.leads;
    } catch (e) {
        if (request === previewRequest)
            previewError.value =
                e instanceof Error ? e.message : 'Erro ao consultar público.';
    } finally {
        previewBusy.value = false;
    }
}
function submit() {
    if (!preview.value?.total || form.processing) return;
    form.post(root);
}
function date(value: string) {
    return new Date(value).toLocaleString('pt-BR', {
        timeZone: props.workspace.timezone,
    });
}
</script>
<template>
    <Head title="Campanhas" />
    <main class="campaign-page">
        <header>
            <div>
                <h1>Campanhas</h1>
                <p>Inicie um fluxo para cada lead do público confirmado.</p>
            </div>
            <AppButton :aria-expanded="open" @click="open = !open">{{
                open ? 'Fechar criação' : 'Nova campanha'
            }}</AppButton>
        </header>
        <p v-if="!enabled" role="status" class="campaign-warning">
            <strong>Disparos desativados.</strong> Você pode preparar e
            confirmar campanhas. Os disparos aguardam a validação operacional.
        </p>
        <form
            v-if="open"
            class="campaign-card campaign-form"
            @submit.prevent="submit"
        >
            <h2>Nova campanha</h2>
            <label
                >Nome<Input v-model="form.name" required maxlength="120"
            /></label>
            <label
                >Fluxo<select v-model="form.flow_id" required>
                    <option value="">Selecione um fluxo ativo</option>
                    <option
                        v-for="flow in flows"
                        :key="flow.id"
                        :value="flow.id"
                    >
                        {{ flow.name }}
                    </option>
                </select></label
            >
            <p v-if="!flows.length" class="campaign-warning">
                Ainda não há fluxos ativos. Ative um fluxo para poder
                selecioná-lo aqui.
            </p>
            <p v-else>
                O fluxo ficará bloqueado para edição, desativação e exclusão até
                o encerramento desta campanha.
            </p>
            <h3>Público da campanha</h3>
            <p>
                Use os filtros para selecionar os leads. A lista definitiva será
                registrada na confirmação.
            </p>
            <LeadFilter v-model="form.filters" :catalog="catalog" show-search />
            <AppButton
                :disabled="previewBusy"
                variant="secondary"
                @click="loadPreview()"
                >{{
                    previewBusy ? 'Consultando…' : 'Contar e visualizar público'
                }}</AppButton
            >
            <p v-if="previewError" role="alert">{{ previewError }}</p>
            <section v-if="preview" aria-live="polite">
                <strong v-if="preview.total"
                    >{{ preview.total }}
                    {{
                        preview.total === 1
                            ? 'lead selecionado'
                            : 'leads selecionados'
                    }}</strong
                >
                <p v-else>
                    Nenhum lead encontrado. Revise os filtros e conte o público
                    novamente.
                </p>
                <ul>
                    <li v-for="lead in preview.data" :key="lead.id">
                        #{{ lead.id }} · {{ privateName(lead.display_name) }}
                    </li>
                </ul>
                <div v-if="preview.last_page > 1" class="campaign-actions">
                    <AppButton
                        variant="ghost"
                        :disabled="previewBusy || preview.current_page <= 1"
                        @click="loadPreview(preview.current_page - 1)"
                        >Anterior</AppButton
                    ><span
                        >{{ preview.current_page }} /
                        {{ preview.last_page }}</span
                    ><AppButton
                        variant="ghost"
                        :disabled="
                            previewBusy ||
                            preview.current_page >= preview.last_page
                        "
                        @click="loadPreview(preview.current_page + 1)"
                        >Próxima</AppButton
                    >
                </div>
            </section>
            <h3>Intervalos e horários</h3>
            <div class="campaign-grid">
                <label
                    >Intervalo mínimo (segundos)<Input
                        v-model="form.interval_min_seconds"
                        type="number"
                        min="1"
                        max="86400"
                        required /></label
                ><label
                    >Intervalo máximo (segundos)<Input
                        v-model="form.interval_max_seconds"
                        type="number"
                        :min="form.interval_min_seconds"
                        max="86400"
                        required /></label
                ><label
                    >Hora inicial<Input
                        v-model="form.window_start"
                        type="time"
                        required /></label
                ><label
                    >Hora final<Input
                        v-model="form.window_end"
                        type="time"
                        required
                /></label>
            </div>
            <p>
                Horários em {{ workspace.timezone }}. A partir da hora final,
                nenhum novo fluxo começa. Os que já começaram continuam
                normalmente.
            </p>
            <label class="campaign-check"
                ><input
                    v-model="form.interrupt_active_flow"
                    type="checkbox"
                />Interromper fluxo ativo do lead. Pausas e atendimento humano
                continuam sendo respeitados.</label
            >
            <label class="campaign-check"
                ><input v-model="scheduled" type="checkbox" />Agendar
                início</label
            ><label v-if="scheduled"
                >Data e hora em {{ workspace.timezone
                }}<Input
                    v-model="form.scheduled_at"
                    type="datetime-local"
                    required
            /></label>
            <h3>Confirmação</h3>
            <p v-if="!preview">
                Clique em “Contar e visualizar público” antes de confirmar.
            </p>
            <p v-else-if="!preview.total">
                A campanha precisa de pelo menos um lead. Revise os filtros e
                conte o público novamente.
            </p>
            <p v-else-if="preview.total > 1">
                Do primeiro ao último início, a estimativa é de {{ estimate }}
                {{ estimate === 1 ? 'minuto' : 'minutos' }}, sem considerar a
                fila, os horários e os limites da conexão.
            </p>
            <label v-if="all" class="campaign-check campaign-warning"
                ><input
                    v-model="form.confirm_all"
                    type="checkbox"
                    required
                />Confirmo a seleção de toda a base.</label
            >
            <label class="campaign-check"
                ><input
                    v-model="form.confirm_audience"
                    type="checkbox"
                    :disabled="!preview?.total"
                    required
                />{{
                    preview?.total
                        ? `Confirmo o público de ${preview.total} ${preview.total === 1 ? 'lead' : 'leads'} e o fluxo selecionado.`
                        : 'Confirmo o público e o fluxo selecionado.'
                }}
                A configuração não poderá ser alterada. A lista final pode
                diferir da prévia.</label
            >
            <div v-if="Object.keys(form.errors).length" role="alert">
                <p v-for="(error, key) in form.errors" :key="key">
                    {{ error }}
                </p>
            </div>
            <AppButton
                type="submit"
                :disabled="
                    form.processing || !preview?.total || !form.confirm_audience
                "
                >{{
                    scheduled ? 'Confirmar agendamento' : 'Confirmar início'
                }}</AppButton
            >
        </form>
        <div class="campaign-card campaign-table">
            <table>
                <thead>
                    <tr>
                        <th>Nome</th>
                        <th>Fluxo</th>
                        <th>Início mínimo</th>
                        <th>Situação</th>
                        <th>Progresso</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="c in campaigns.data" :key="c.id">
                        <td data-label="Nome">
                            <Link :href="`${root}/${c.id}`">{{ c.name }}</Link>
                        </td>
                        <td data-label="Fluxo">
                            {{ c.flow?.name || 'Fluxo removido' }}
                        </td>
                        <td data-label="Início mínimo">
                            {{ date(c.scheduled_at) }}
                        </td>
                        <td data-label="Situação">
                            {{ campaignStates[c.status] }}
                        </td>
                        <td data-label="Progresso">
                            {{ c.processed_count }} de {{ c.leads_count }}
                            {{
                                c.leads_count === 1
                                    ? 'lead processado'
                                    : 'leads processados'
                            }}
                            · {{ c.started_count }}
                            {{
                                c.started_count === 1
                                    ? 'fluxo iniciado'
                                    : 'fluxos iniciados'
                            }}
                        </td>
                    </tr>
                    <tr v-if="!campaigns.data.length">
                        <td colspan="5">Nenhuma campanha criada.</td>
                    </tr>
                </tbody>
            </table>
        </div>
        <nav class="campaign-actions" aria-label="Paginação">
            <Link v-if="campaigns.prev_page_url" :href="campaigns.prev_page_url"
                >Anterior</Link
            ><Link
                v-if="campaigns.next_page_url"
                :href="campaigns.next_page_url"
                >Próxima</Link
            >
        </nav>
    </main>
</template>
