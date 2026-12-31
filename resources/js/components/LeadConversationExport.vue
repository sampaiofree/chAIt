<script setup lang="ts">
import AppButton from '@/components/AppButton.vue';
import AppFormDialog from '@/components/AppFormDialog.vue';
import { Input } from '@/components/ui/input';
import { Download } from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

type ExportState = {
    status: 'idle' | 'queued' | 'processing' | 'ready' | 'failed';
    id?: string;
    period?: { message_from?: string; message_to?: string };
};

const props = defineProps<{
    workspaceId: number;
    appliedFilters: Record<string, unknown>;
    total: number;
}>();
const root = `/workspaces/${props.workspaceId}/leads/exports`;
const state = ref<ExportState>({ status: 'idle' });
const open = ref(false);
const starting = ref(false);
const error = ref('');
const from = ref('');
const to = ref('');
const pending = computed(() =>
    ['queued', 'processing'].includes(state.value.status),
);
let timer: ReturnType<typeof setTimeout> | undefined;
let mounted = true;
let revision = 0;

function schedule() {
    clearTimeout(timer);
    if (mounted && pending.value) timer = setTimeout(refresh, 3000);
}

async function refresh() {
    const currentRevision = revision;
    try {
        const response = await fetch(root, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
            cache: 'no-store',
        });
        if (response.status === 403 || response.status === 401) {
            if (mounted && currentRevision === revision) {
                state.value = { status: 'failed' };
            }
            return;
        }
        if (!response.ok) throw new Error();
        const data: ExportState = await response.json();
        if (mounted && !starting.value && currentRevision === revision) {
            state.value = data;
        }
    } catch {
        // A transient polling error must not discard the running export.
    } finally {
        schedule();
    }
}

function showDialog() {
    error.value = '';
    from.value = '';
    to.value = '';
    open.value = true;
}

async function start() {
    if (starting.value || pending.value) return;
    starting.value = true;
    revision++;
    error.value = '';
    clearTimeout(timer);
    try {
        const response = await fetch(root, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN':
                    document.querySelector<HTMLMetaElement>(
                        'meta[name="csrf-token"]',
                    )?.content || '',
            },
            credentials: 'same-origin',
            body: JSON.stringify({
                ...props.appliedFilters,
                message_from: from.value || null,
                message_to: to.value || null,
            }),
        });
        if (!response.ok) {
            if (response.status === 409) {
                state.value = { status: 'queued' };
                open.value = false;
                return;
            }
            error.value =
                response.status === 422
                    ? 'Confira o período das mensagens e os filtros aplicados.'
                    : 'Não foi possível iniciar a exportação. Tente novamente.';
            return;
        }
        state.value = await response.json();
        open.value = false;
    } catch {
        error.value = 'Não foi possível iniciar a exportação. Tente novamente.';
    } finally {
        starting.value = false;
        schedule();
    }
}

onMounted(refresh);
onBeforeUnmount(() => {
    mounted = false;
    revision++;
    clearTimeout(timer);
});
</script>

<template>
    <div class="flex flex-wrap items-center gap-2">
        <AppButton
            variant="secondary"
            :disabled="pending || starting || !total"
            @click="showDialog"
            ><Download :size="16" />Exportar conversas</AppButton
        >
        <span v-if="pending" class="text-sm text-muted-foreground" role="status"
            >Preparando exportação…</span
        >
        <a
            v-else-if="state.status === 'ready' && state.id"
            :href="`${root}/${state.id}/download`"
            class="text-sm underline"
            >Baixar última exportação (JSON)</a
        >
        <span
            v-else-if="state.status === 'failed'"
            class="text-sm text-destructive"
            role="alert"
            >Falha na última exportação. Tente novamente.</span
        >
    </div>
    <AppFormDialog
        v-model:open="open"
        title="Exportar conversas"
        description="A exportação inclui as mensagens salvas neste workspace e considera os filtros aplicados em todas as páginas da lista de leads."
        :busy="starting"
        v-slot="{ close }"
    >
        <form @submit.prevent="start">
            <div class="form-fields">
                <p class="text-sm">
                    {{ total }}
                    {{
                        total === 1
                            ? 'lead na lista atual'
                            : 'leads na lista atual'
                    }}
                </p>
                <p class="text-sm text-muted-foreground">
                    Período das mensagens (opcional). Deixe as duas datas em
                    branco para exportar todo o histórico local.
                </p>
                <div class="form-field">
                    <label for="export-message-from">Data inicial</label>
                    <Input
                        id="export-message-from"
                        v-model="from"
                        type="date"
                        :max="to || undefined"
                        :required="Boolean(to)"
                        :disabled="starting"
                    />
                </div>
                <div class="form-field">
                    <label for="export-message-to">Data final</label>
                    <Input
                        id="export-message-to"
                        v-model="to"
                        type="date"
                        :min="from || undefined"
                        :required="Boolean(from)"
                        :disabled="starting"
                    />
                </div>
                <p class="text-sm text-muted-foreground">
                    O arquivo JSON ficará disponível por até 24 horas. Não serão
                    consultadas mensagens ou mídias na UAZAPI.
                </p>
                <p v-if="error" class="form-error" role="alert">{{ error }}</p>
            </div>
            <div class="form-actions">
                <AppButton
                    variant="secondary"
                    :disabled="starting"
                    @click="close()"
                    >Cancelar</AppButton
                >
                <AppButton type="submit" :loading="starting"
                    >Exportar JSON</AppButton
                >
            </div>
        </form>
    </AppFormDialog>
</template>
