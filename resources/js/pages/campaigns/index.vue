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
            <AppButton @click="open = !open">{{
                open ? 'Fechar criação' : 'Nova campanha'
            }}</AppButton>
        </header>
        <AppNotice v-if="!enabled"
            >Os disparos aguardam ativação após validação operacional. Você pode
            preparar e confirmar campanhas.</AppNotice
        >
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
            <p>
                O fluxo ficará bloqueado para edição, desativação e exclusão até
                o encerramento desta campanha.
            </p>
            <h3>Público estático</h3>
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
                <strong>{{ preview.total }} leads selecionados</strong>
                <ul>
                    <li v-for="lead in preview.data" :key="lead.id">
                        #{{ lead.id }} · {{ privateName(lead.display_name) }}
                    </li>
                </ul>
                <div class="campaign-actions">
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
                Fuso: {{ workspace.timezone }}. A janela limita novos inícios;
                fluxos iniciados continuam normalmente. A hora final é
                exclusiva.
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
            <p v-if="preview">
                Tempo teórico entre inícios: aproximadamente
                {{ estimate }} minutos, sem considerar fila, janela e limites da
                conexão. Não garante prazo nem entrega de mensagens.
            </p>
            <label v-if="all" class="campaign-check"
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
                />Confirmo o público de {{ preview?.total ?? '…' }} leads e o
                fluxo selecionado. A configuração será imutável; a captura final
                pode divergir da prévia.</label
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
                        <td>
                            <Link :href="`${root}/${c.id}`">{{ c.name }}</Link>
                        </td>
                        <td>
                            {{ c.flow?.name || 'Fluxo removido' }}
                        </td>
                        <td>{{ date(c.scheduled_at) }}</td>
                        <td>{{ campaignStates[c.status] }}</td>
                        <td>
                            {{ c.processed_count }} /
                            {{ c.leads_count }} processados ·
                            {{ c.started_count }} fluxos iniciados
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
