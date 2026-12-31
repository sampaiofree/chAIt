<script setup lang="ts">
import { Head, Link, router, usePoll } from '@inertiajs/vue3';
import { ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import { useAppDialog } from '@/composables/useAppDialog';
import {
    campaignStates,
    recipientStates,
    campaignReasons,
} from '@/lib/campaigns';
import LeadFilter from '@/components/LeadFilter.vue';
import type { LeadFilterCatalog, LeadFilters } from '@/lib/leadFilters';
import '@/../css/campaigns.css';
const props = defineProps<{
    workspace: { id: number; timezone: string };
    campaign: {
        id: number;
        name: string;
        status: string;
        scheduled_at: string;
        blocked_reason: string | null;
        window_start: string;
        window_end: string;
        timezone: string;
        interval_min_seconds: number;
        interval_max_seconds: number;
        interrupt_active_flow: boolean;
        next_dispatch_at: string | null;
        filters: LeadFilters;
    };
    catalog: LeadFilterCatalog;
    counts: Record<string, number>;
    flowName: string | null;
    leads: {
        data: {
            id: number;
            lead_id: number;
            status: string;
            reason_code: string | null;
            execution_id: number | null;
        }[];
        total: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
}>();
const root = `/workspaces/${props.workspace.id}/campaigns`;
const { dialog, confirm, finish } = useAppDialog();
const busy = ref(false),
    error = ref('');
usePoll(10000, { only: ['campaign', 'counts', 'leads'] });
function date(value: string) {
    return new Date(value).toLocaleString('pt-BR', {
        timeZone: props.campaign.timezone,
    });
}
async function action(value: string) {
    if (busy.value) return;
    if (
        ['cancel', 'delete'].includes(value) &&
        !(await confirm(
            value === 'delete'
                ? 'Excluir esta campanha? Os disparos pendentes serão cancelados e o histórico será preservado para auditoria.'
                : 'Cancelar os disparos pendentes? Fluxos já iniciados continuarão.',
            'Confirmar ação',
            'danger',
        ))
    )
        return;
    busy.value = true;
    error.value = '';
    router.post(
        `${root}/${props.campaign.id}/${value}`,
        {},
        {
            preserveScroll: true,
            onError: () => (error.value = 'Não foi possível concluir a ação.'),
            onFinish: () => (busy.value = false),
        },
    );
}
</script>
<template>
    <Head :title="campaign.name" /><AppDialog
        :dialog="dialog"
        @resolve="finish"
    />
    <main class="campaign-page">
        <Link :href="root">← Campanhas</Link>
        <header>
            <div>
                <h1>{{ campaign.name }}</h1>
                <p>
                    {{ campaignStates[campaign.status] }} ·
                    {{ flowName || 'Fluxo removido' }}
                </p>
            </div>
        </header>
        <p
            v-if="campaign.blocked_reason"
            role="status"
            class="campaign-warning"
        >
            {{
                campaignReasons[campaign.blocked_reason] ||
                campaign.blocked_reason
            }}
        </p>
        <p v-if="error" role="alert">{{ error }}</p>
        <div class="campaign-actions">
            <template
                v-if="!['completed', 'cancelled'].includes(campaign.status)"
                ><AppButton
                    v-if="
                        campaign.status !== 'paused' &&
                        campaign.status !== 'blocked'
                    "
                    variant="secondary"
                    :disabled="busy"
                    @click="action('pause')"
                    >Pausar</AppButton
                ><AppButton
                    v-if="['paused', 'blocked'].includes(campaign.status)"
                    :disabled="busy"
                    @click="action('resume')"
                    >Retomar</AppButton
                ><AppButton
                    variant="secondary"
                    :disabled="busy"
                    @click="action('cancel')"
                    >Cancelar</AppButton
                ></template
            ><AppButton
                variant="danger"
                :disabled="busy"
                @click="action('delete')"
                >Excluir campanha</AppButton
            >
        </div>
        <section class="campaign-card">
            <h2>Progresso do público confirmado</h2>
            <p>Total: {{ leads.total }}</p>
            <div class="campaign-grid campaign-results">
                <p v-for="(label, status) in recipientStates" :key="status">
                    {{ label }}: <strong>{{ counts[status] || 0 }}</strong>
                </p>
            </div>
            <p>
                <strong
                    >Um fluxo iniciado não garante a entrega da
                    mensagem.</strong
                >
                Pausar ou cancelar afeta somente os inícios pendentes.
            </p>
        </section>
        <section class="campaign-card">
            <h2>Configuração confirmada</h2>
            <p>
                Início mínimo: {{ date(campaign.scheduled_at) }} ·
                {{ campaign.timezone }}
            </p>
            <p>
                Janela: {{ campaign.window_start }}–{{ campaign.window_end }} ·
                Intervalo: {{ campaign.interval_min_seconds }}–{{
                    campaign.interval_max_seconds
                }}
                segundos
            </p>
            <p>
                Interromper fluxo ativo:
                {{ campaign.interrupt_active_flow ? 'Sim' : 'Não' }}
            </p>
            <p v-if="campaign.next_dispatch_at">
                Próximo início permitido a partir de:
                {{ date(campaign.next_dispatch_at) }}
            </p>
            <details>
                <summary>Filtros confirmados</summary>
                <fieldset disabled>
                    <LeadFilter
                        :model-value="campaign.filters"
                        :catalog="catalog"
                        show-search
                    />
                </fieldset>
            </details>
        </section>
        <div class="campaign-card campaign-table">
            <table>
                <thead>
                    <tr>
                        <th>Lead</th>
                        <th>Resultado</th>
                        <th>Motivo</th>
                        <th>Execução</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="lead in leads.data" :key="lead.id">
                        <td data-label="Lead">#{{ lead.lead_id }}</td>
                        <td data-label="Resultado">
                            {{ recipientStates[lead.status] }}
                        </td>
                        <td data-label="Motivo">
                            {{
                                lead.reason_code
                                    ? campaignReasons[lead.reason_code] ||
                                      lead.reason_code
                                    : '—'
                            }}
                        </td>
                        <td data-label="Execução">
                            {{ lead.execution_id || '—' }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <nav class="campaign-actions" aria-label="Paginação">
            <Link v-if="leads.prev_page_url" :href="leads.prev_page_url"
                >Anterior</Link
            ><Link v-if="leads.next_page_url" :href="leads.next_page_url"
                >Próxima</Link
            >
        </nav>
    </main>
</template>
