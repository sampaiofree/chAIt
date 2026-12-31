<script setup lang="ts">
import { usePrivacy } from '@/composables/usePrivacy';
import PrivatePhone from '@/components/PrivatePhone.vue';
const {
    phone: privatePhone,
    name: privateName,
    enabled: privacyEnabled,
} = usePrivacy();
import { providerFetch } from '@/lib/providerFetch';
import AppNotice from '@/components/AppNotice.vue';
import AppLoading from '@/components/AppLoading.vue';
import {
    cacheGet,
    cachePut,
    clearChatCache,
    forgetChatCache,
} from '@/lib/chatCache';
import {
    mergeChatMessages,
    nextMessageStatus,
    sameChatMessage,
} from '@/lib/chatState';
import { openChatRealtime, type ChatUpdate } from '@/lib/chatRealtime';
import { formatMessageDate } from '@/lib/messageDate';
import { Textarea } from '@/components/ui/textarea';
import { Head, Link, usePage } from '@inertiajs/vue3';
import { Button } from '@/components/ui/button';
import { useVoiceRecorder } from '@/composables/useVoiceRecorder';
import { useAppNotifications } from '@/composables/useAppNotifications';
import { useNavigation } from '@/composables/useNavigation';
import ContactSequence from '@/components/ContactSequence.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppButton from '@/components/AppButton.vue';
import AppSelect from '@/components/AppSelect.vue';
import { Input } from '@/components/ui/input';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import {
    ArrowLeft,
    ArrowDown,
    Search,
    ListFilter,
    Plus,
    Send,
    X,
    PanelRightClose,
    ContactRound,
    CircleCheck,
    CirclePause,
    CircleOff,
    MessagesSquare,
    Phone,
    Workflow,
} from '@lucide/vue';
import { Mic } from '@lucide/vue';
import { useAppDialog } from '@/composables/useAppDialog';
import {
    computed,
    onMounted,
    nextTick,
    onUnmounted,
    reactive,
    ref,
    watch,
    type Directive,
} from 'vue';

type Contact = {
    id: number;
    display_name: string | null;
    phone: string | null;
    email: string | null;
    cpf: string | null;
    avatar_url?: string | null;
    tags?: { id: number; name: string }[];
    custom_fields?: { id: number; name: string | null; value: string | null }[];
};
type Note = {
    id: number;
    body: string;
    author: string | null;
    created_at: string;
};
type Thread = {
    id: number;
    status: string;
    last_message_at: string | null;
    last_inbound_at: string | null;
    last_message_preview?: string | null;
    last_message_type?: string | null;
    revision?: number;
    tags?: { id: number; name: string }[];
    unread_count: number;
    unread_version: number;
    assigned_to: { id: number; name: string } | null;
    contact: Contact;
    notes?: Note[];
    automation?: {
        state: 'unavailable' | 'allowed' | 'paused';
        pause_reasons: ('manual' | 'human')[];
        execution_status:
            | 'running'
            | 'waiting_reply'
            | 'waiting_menu'
            | 'waiting_ai'
            | null;
        can_resume: boolean;
        can_pause: boolean;
        expires_at: string | null;
    };
};
type Message = {
    id: string;
    from_me: boolean;
    whatsapp_id?: string | null;
    status?: string;
    type: string;
    text: string;
    caption?: string;
    media_url?: string | null;
    media_endpoint?: string | null;
    track_id?: string | null;
    timestamp?: string | null;
    is_image?: boolean;
    sending_status?: 'sending' | 'sent' | 'confirmation_pending' | 'failed';
    object_url?: string;
    thread_id?: number;
    is_audio?: boolean;
    is_voice?: boolean;
    mime_type?: string | null;
    duration_seconds?: number | null;
    media_unavailable?: boolean;
    media_loading?: boolean;
    media_error?: boolean;
};
const page = usePage<any>();
const { dialog, alert, confirm, finish } = useAppDialog();
const { notify } = useAppNotifications();
const workspace = computed(() => page.props.workspace);
const displayNow = ref(new Date());
let dateLabelTimer: number | undefined;
function refreshDateLabels() {
    displayNow.value = new Date();
    if (realtimeEnabled && window24h.value !== 'all') refreshThreadList();
}

const me = computed(() => page.props.currentUser);
const isAdmin = computed(() => page.props.isAdmin);

const realtimeEnabled = !!page.props.chatRealtime?.enabled;
let realtime: ReturnType<typeof openChatRealtime> | undefined;
const realtimeConnected = ref(false);
const liveMessages = new Map<number, Message[]>();
const liveStatuses = new Map<string, string>();
const nextCursor = ref<string | null>(null);
const loadingThreads = ref(false);
const threadsReady = ref(false);
const threadsError = ref(false);
const historyLoading = ref(false);
const historyError = ref(false);
let searchGeneration = 0;
let searchTimer: ReturnType<typeof setTimeout> | undefined;
let listAbort: AbortController | undefined;
const threads = ref<Thread[]>([]);
const chatAllowed = ref(false);
const chatAccessStatus = ref('checking');
const accessChecking = ref(false);
let accessCheckGeneration = 0;
let accessTimer: ReturnType<typeof setInterval> | undefined;
async function checkChatAccess() {
    const checkedWorkspace = workspace.value.id;
    const generation = ++accessCheckGeneration;
    accessChecking.value = true;
    try {
        const draftIds = new Set<number>();
        if (selected.value) draftIds.add(selected.value.id);
        for (const thread of threads.value) draftIds.add(thread.id);
        const prefix = `chait-draft:${me.value.id}:${checkedWorkspace}:`;
        try {
            for (let i = 0; i < sessionStorage.length; i++) {
                const key = sessionStorage.key(i);
                if (key?.startsWith(prefix))
                    draftIds.add(Number(key.slice(prefix.length)));
            }
        } catch {
            /* Storage unavailable. */
        }
        for (const key of memoryDrafts.keys())
            if (key.startsWith(prefix))
                draftIds.add(Number(key.slice(prefix.length)));
        const query = new URLSearchParams();
        for (const id of [...draftIds]
            .filter(Number.isSafeInteger)
            .slice(0, 200))
            query.append('draft_ids[]', String(id));
        const response = await fetch(
            `/workspaces/${checkedWorkspace}/chat-access${query.size ? `?${query}` : ''}`,
            { headers: { Accept: 'application/json' } },
        );
        const result = await response.json();
        if (
            generation !== accessCheckGeneration ||
            checkedWorkspace !== workspace.value.id
        )
            return;
        if (result.revoked_draft_ids?.length) void clearChatCache();
        for (const id of result.revoked_draft_ids || [])
            forgetConversation(Number(id));
        if (
            result.permissions_signature &&
            result.permissions_signature !== page.props.chatPermissionsSignature
        ) {
            invalidateChatAccess();
            return;
        }
        const previous = chatAllowed.value;
        chatAllowed.value = response.ok && result.allowed === true;
        if (chatAllowed.value && !previous) void loadThreads();
        chatAccessStatus.value = result.status || 'unavailable';
    } catch {
        if (
            generation !== accessCheckGeneration ||
            checkedWorkspace !== workspace.value.id
        )
            return;
        chatAllowed.value = false;
        chatAccessStatus.value = 'unavailable';
    } finally {
        if (generation === accessCheckGeneration) accessChecking.value = false;
    }
    if (!chatAllowed.value) {
        listAbort?.abort();
        threads.value = [];
        selected.value = null;
        messages.value = [];
        liveMessages.clear();
        liveStatuses.clear();
        void clearChatCache();
    }
}

const selected = ref<Thread | null>(null);
const navigationKey = `chait-navigation:${me.value.id}:${workspace.value.id}`;
let restoredNavigation: any = {};
try {
    restoredNavigation = JSON.parse(
        sessionStorage.getItem(navigationKey) || '{}',
    );
} catch {
    /* Empty navigation state. */
}
const isMobileEntry = window.matchMedia('(max-width: 1023px)').matches;
const initialThreadId = Number(
    new URLSearchParams(page.url.split('?')[1] || '').get('thread_id') ||
        (!isMobileEntry ? restoredNavigation.threadId : null),
);
const pendingThreadId = ref<number | null>(
    Number.isSafeInteger(initialThreadId) && initialThreadId > 0
        ? initialThreadId
        : null,
);
const messages = ref<Message[]>([]);
const connection = ref<{
    status: string;
    phone: string | null;
    provider_available?: boolean;
    last_checked_at?: string | null;
} | null>(null);
const workspaceTags = computed(
    () =>
        (page.props.tags ?? []) as {
            id: number;
            name: string;
            color: string;
        }[],
);
const historyLimited = ref(false);
const olderHistoryError = ref(false);
const historySyncStatus = ref('not_requested');
let historySyncTimer: ReturnType<typeof setTimeout> | undefined;
function applyHistoryState(state: {
    history_sync_status?: string;
    history_limited?: boolean;
}) {
    historyLimited.value = !!state.history_limited;
    historySyncStatus.value = state.history_sync_status || 'not_requested';
    clearTimeout(historySyncTimer);
    if (historySyncStatus.value === 'pending') {
        historySyncTimer = setTimeout(() => {
            historySyncStatus.value = 'failed';
        }, 180000);
    }
}
const emptyHistoryMessage = computed(() => {
    if (historySyncStatus.value === 'pending')
        return 'Buscando mensagens recentes…';
    if (historySyncStatus.value === 'synced')
        return 'Nenhuma mensagem disponível nesta consulta. O histórico anterior pode não estar disponível.';
    if (historySyncStatus.value === 'disconnected')
        return 'Nenhuma mensagem armazenada nesta conversa. Conecte o WhatsApp para buscar mensagens recentes.';
    return 'Ainda não há mensagens armazenadas nesta conversa.';
});
const historyNextCursor = ref<string | null>(null);
const loadingOlder = ref(false);
const messagesElement = ref<HTMLElement | null>(null);
const isAtLatest = ref(true);
const hasNewMessages = ref(false);
const historyReadVersion = ref<number | null>(null);
const search = ref(restoredNavigation.search || '');
const assignmentOptions = [
    { value: 'all', title: 'Todos' },
    { value: 'mine', title: 'Meus' },
    { value: 'unassigned', title: 'Não atribuídos' },
];
const assignment = ref(restoredNavigation.assignment || 'all');
const assignmentCounts = ref<Record<string, number> | null>(null);
const statusFilter = ref(restoredNavigation.status || 'all');
const appliedTagIds = ref<number[]>(restoredNavigation.tags || []);
type Window24h = 'all' | 'active' | 'inactive';
const window24h = ref<Window24h>(
    ['active', 'inactive'].includes(restoredNavigation.window_24h)
        ? restoredNavigation.window_24h
        : 'all',
);
const draftWindow24h = ref<Window24h>('all');
const filterOpen = ref(false);
const draftAssignment = ref('all');
const draftOpenOnly = ref(false);
const draftTagIds = ref<number[]>([]);
const tagSearch = ref('');
const filteredTags = computed(() =>
    workspaceTags.value.filter((tag) =>
        tag.name
            .toLocaleLowerCase()
            .includes(tagSearch.value.trim().toLocaleLowerCase()),
    ),
);
const selectedFilterTags = computed(() =>
    workspaceTags.value.filter((tag) => draftTagIds.value.includes(tag.id)),
);
watch(filterOpen, () => (tagSearch.value = ''));
const activeFilterCount = computed(
    () =>
        Number(assignment.value !== 'all') +
        Number(statusFilter.value === 'open') +
        Number(appliedTagIds.value.length > 0) +
        Number(window24h.value !== 'all'),
);
function openFilters() {
    draftWindow24h.value = window24h.value;
    draftAssignment.value = assignment.value;
    draftOpenOnly.value = statusFilter.value === 'open';
    draftTagIds.value = [...appliedTagIds.value];
    filterOpen.value = true;
}
function applyFilters() {
    window24h.value = draftWindow24h.value;
    assignment.value = draftAssignment.value;
    statusFilter.value = draftOpenOnly.value ? 'open' : 'all';
    appliedTagIds.value = [...draftTagIds.value];
    filterOpen.value = false;
}
function clearFilters() {
    window24h.value = 'all';
    assignment.value = 'all';
    statusFilter.value = 'all';
    appliedTagIds.value = [];
    filterOpen.value = false;
}
const draft = ref('');
const memoryDrafts = new Map<string, string>();
const draftStorageUnavailable = ref(false);
const draftKey = (id: number) =>
    `chait-draft:${me.value.id}:${workspace.value.id}:${id}`;
watch(
    draft,
    (value) => {
        if (!selected.value) return;
        memoryDrafts.set(draftKey(selected.value.id), value);
        try {
            if (value)
                sessionStorage.setItem(draftKey(selected.value.id), value);
            else sessionStorage.removeItem(draftKey(selected.value.id));
        } catch {
            draftStorageUnavailable.value = true;
        }
    },
    { flush: 'sync' },
);
const noteDraft = ref('');
const assignUserId = ref('');
const busy = ref(false);
const automationBusy = ref(false);
const pauseFormOpen = ref(false);
const automationError = ref('');
const pauseForm = reactive({
    choice: '30m' as '30m' | '1h' | 'custom' | 'indefinite',
    date: '',
    time: '',
});
const automationTimezone = computed(() => workspace.value.timezone || 'UTC');
const automationPauseLabel = computed(() => {
    const automation = selected.value?.automation;
    if (!automation?.pause_reasons.includes('manual')) return '';
    if (!automation.expires_at) return 'Até retomar manualmente';
    const parts = new Intl.DateTimeFormat('pt-BR', {
        timeZone: automationTimezone.value,
        day: '2-digit',
        month: '2-digit',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
    }).formatToParts(new Date(automation.expires_at));
    const part = (type: Intl.DateTimeFormatPartTypes) =>
        parts.find((value) => value.type === type)?.value;
    return `Até ${part('day')}/${part('month')}/${part('year')} às ${part('hour')}:${part('minute')}`;
});
const pauseChoices = [
    { value: '30m', label: '30 minutos', description: 'Uma pausa rápida.' },
    { value: '1h', label: '1 hora', description: 'Uma pausa por uma hora.' },
    {
        value: 'custom',
        label: 'Escolher data e horário',
        description: 'Defina quando a pausa termina.',
    },
    {
        value: 'indefinite',
        label: 'Sem prazo',
        description: 'Até retomar manualmente.',
    },
] as const;
const automationRegion = ref<HTMLElement | null>(null);
const automationStatus = computed(() => {
    switch (selected.value?.automation?.state) {
        case 'paused':
            return 'Pausada';
        case 'unavailable':
            return 'Indisponível';
        default:
            return 'Liberada';
    }
});
function pausePayload() {
    if (pauseForm.choice === 'indefinite') return { mode: 'indefinite' };
    if (pauseForm.choice === 'custom') {
        return {
            mode: 'timed',
            expires_at: `${pauseForm.date}T${pauseForm.time}`,
        };
    }
    const minutes = pauseForm.choice === '30m' ? 30 : 60;
    const deadline = new Date(
        Math.ceil((Date.now() + minutes * 60_000) / 60_000) * 60_000,
    );
    const parts = new Intl.DateTimeFormat('en-CA', {
        timeZone: automationTimezone.value,
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
    }).formatToParts(deadline);
    const part = (type: Intl.DateTimeFormatPartTypes) =>
        parts.find((value) => value.type === type)?.value;
    return {
        mode: 'timed',
        expires_at: `${part('year')}-${part('month')}-${part('day')}T${part('hour')}:${part('minute')}`,
    };
}
async function focusAutomation(selector: string) {
    await nextTick();
    const region = automationRegion.value;
    (
        region?.querySelector<HTMLElement>(selector) ??
        region?.querySelector<HTMLElement>('[data-automation-status]')
    )?.focus();
}
function cancelPauseForm() {
    resetPauseForm();
    void focusAutomation('[data-pause-trigger]');
}
const mobilePane = ref<'list' | 'chat' | 'profile'>('list');

const profileCollapsed = ref(
    restoredNavigation.profileCollapsed ?? window.innerWidth < 1200,
);
const contactAvatars = reactive<Record<number, string | null>>({});
const avatarLoaded = new Set<number>();
const avatarRetries = new Set<number>();
const visibleAvatars = new Set<number>();
const pendingMedia = ref<Message[]>([]);
const expandedImage = ref('');
const imageDialog = ref<HTMLDialogElement | null>(null);
const renewedMedia = new Set<string>();
const loadingMedia = new Set<string>();
const mediaCache = new Map<
    string,
    { url: string | null; unavailable: boolean; retryAt?: number }
>();
const visibleImages = new Set<string>();
const imageQueue = new Map<string, Message>();
const contactForm = reactive({
    display_name: '',
    email: '',
    cpf: '',
});
let statusTimer = 0;
let listTimer = 0;
let historyWindowShifted = false;
let renderedThreadId: number | null = null;
let historyGeneration = 0;
let historyEpoch = 0;
let historyWindowCursor: string | null = null;
let historyRead: Promise<void> | null = null;
let historyRefresh: Promise<void> | null = null;
let historySyncPending = false;
let restoringHistoryPosition = false;
const historyRefreshing = ref(false);
let lastReadAttempt: string | null = null;
const csrf = () =>
    document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')
        ?.content || '';
const root = () => `/workspaces/${workspace.value.id}`;

async function api(path: string, init: RequestInit = {}) {
    const headers = new Headers(init.headers);
    headers.set('X-CSRF-TOKEN', csrf());
    headers.set('Accept', 'application/json');
    if (!(init.body instanceof FormData))
        headers.set('Content-Type', 'application/json');
    if (
        realtimeEnabled &&
        /\/(send|avatar|media|read)(\/|\?|$)/.test(path) &&
        realtime &&
        !realtimeConnected.value &&
        !(await realtime.ready)
    )
        throw new Error(
            'O tempo real está indisponível. Aguarde a conexão antes de iniciar uma operação.',
        );
    const response = await providerFetch(path, {
        ...init,
        headers,
        credentials: 'same-origin',
    });
    const data = await response.json().catch(() => ({}));
    if (!response.ok) {
        const error: any = new Error(
            data.message || 'Não foi possível concluir a operação.',
        );
        error.status = response.status;
        error.data = data.data;
        error.errors = data.errors;
        throw error;
    }
    if (
        realtimeEnabled &&
        response.status === 202 &&
        data.data?.operation_id &&
        realtime
    ) {
        const outcome = await realtime.operation(data.data.operation_id);
        if (['failed', 'cancelled', 'expired'].includes(outcome.status)) {
            const error: any = new Error(
                outcome.result?.message || 'A operação não foi concluída.',
            );
            error.status = 422;
            error.data = { status: 'failed' };
            throw error;
        }
        return outcome.result;
    }
    return data;
}
function params() {
    const q = new URLSearchParams({
        assignment: assignment.value,
        status: statusFilter.value,
        window_24h: window24h.value,
        search: search.value,
    });
    for (const id of appliedTagIds.value) q.append('tag_ids[]', `${id}`);
    const threadId = pendingThreadId.value ?? selected.value?.id;
    if (threadId) q.set('thread_id', `${threadId}`);
    return q;
}
const cacheKey = (suffix: string) =>
    `${page.props.chatCacheContext}:${workspace.value.id}:${suffix}`;
function listCacheKey() {
    const query = params();
    query.delete('thread_id');
    return cacheKey(`list:${query.toString()}`);
}
function refreshThreadList() {
    if (document.hidden || loadingThreads.value || searchTimer !== undefined)
        return;
    void loadThreads();
}
async function loadThreads(append = false) {
    if (!chatAllowed.value) return;
    const generation = searchGeneration;
    const previousId = selected.value?.id;
    listAbort?.abort();
    listAbort = new AbortController();
    const request = listAbort;
    loadingThreads.value = true;
    threadsError.value = false;
    const key = listCacheKey();
    let completed = false;
    if (!append)
        void cacheGet<{ data: Thread[]; next_cursor: string | null }>(key).then(
            (cached) => {
                if (
                    !cached ||
                    completed ||
                    request.signal.aborted ||
                    generation !== searchGeneration
                )
                    return;
                threads.value = cached.data;
                nextCursor.value = cached.next_cursor;
                threadsReady.value = true;
                if (
                    !selected.value &&
                    (!isMobileEntry || pendingThreadId.value !== null)
                ) {
                    const requestedId = pendingThreadId.value;
                    const cachedSelection = requestedId
                        ? cached.data.find(
                              (thread) => thread.id === requestedId,
                          )
                        : cached.data[0];
                    if (cachedSelection)
                        choose(cachedSelection, requestedId !== null);
                }
            },
        );
    try {
        const query = params();
        if (append && nextCursor.value) query.set('cursor', nextCursor.value);
        const result = await api(`${root()}/conversations?${query}`, {
            signal: request.signal,
        });
        completed = true;
        if (request.signal.aborted || generation !== searchGeneration) return;
        assignmentCounts.value = result.counts ?? null;
        if (!append)
            void cachePut(key, {
                data: result.data,
                next_cursor: result.next_cursor,
            });
        const combined = append
            ? [...threads.value, ...result.data]
            : result.data;
        threads.value = Array.from(
            new Map<number, Thread>(
                combined.map((item: Thread) => [item.id, item]),
            ).values(),
        );
        threadsReady.value = true;
        nextCursor.value = result.next_cursor;
        if (
            !append &&
            selected.value &&
            !threads.value.some((item) => item.id === selected.value?.id) &&
            result.selected_thread?.id !== selected.value.id
        ) {
            resetHistoryRequests();
            forgetConversation(selected.value.id);
            void clearChatCache();
        }
        if (selected.value)
            selected.value =
                threads.value.find((item) => item.id === selected.value?.id) ||
                (result.selected_thread?.id === selected.value.id
                    ? result.selected_thread
                    : null);
        if (
            !selected.value &&
            (!isMobileEntry || pendingThreadId.value !== null) &&
            result.selected_thread &&
            (pendingThreadId.value === null ||
                result.selected_thread.id === pendingThreadId.value)
        )
            choose(result.selected_thread, pendingThreadId.value !== null);
        else if (
            !realtimeEnabled &&
            selected.value?.id === previousId &&
            !append
        )
            await loadHistory();
    } catch {
        if (!request.signal.aborted) threadsError.value = true;
    } finally {
        if (listAbort === request) {
            loadingThreads.value = false;
        }
    }
}
function resetHistoryRequests() {
    historyEpoch++;
    historyGeneration++;
    historyRead = null;
    historyRefresh = null;
    historySyncPending = false;
    historyWindowCursor = null;
    historyRefreshing.value = false;
    restoringHistoryPosition = false;
    loadingOlder.value = false;
}
async function queueHistoryRead(work: () => Promise<void>) {
    const epoch = historyEpoch;
    const previous = historyRead;
    const request = (async () => {
        await previous;
        if (epoch === historyEpoch) await work();
    })();
    historyRead = request;
    try {
        await request;
    } finally {
        if (historyRead === request) historyRead = null;
    }
}
function refreshSyncedHistory() {
    historySyncPending = true;
    if (historyRefresh) return;
    const epoch = historyEpoch;
    historyRefresh = queueHistoryRead(async () => {
        historySyncPending = false;
        historyRefreshing.value = true;
        if (selected.value) liveMessages.delete(selected.value.id);
        try {
            await readHistory(false, true);
        } finally {
            if (epoch === historyEpoch) historyRefreshing.value = false;
        }
    }).finally(() => {
        if (epoch !== historyEpoch) return;
        historyRefresh = null;
        if (historySyncPending) refreshSyncedHistory();
    });
}
function loadHistory(sync = false) {
    return queueHistoryRead(() => readHistory(sync));
}
function captureHistoryPosition() {
    const element = messagesElement.value;
    if (!element) return null;
    const bounds = element.getBoundingClientRect();
    const row = Array.from(
        element.querySelectorAll<HTMLElement>('[data-message-id]'),
    ).find((item) => {
        const rect = item.getBoundingClientRect();
        return rect.bottom > bounds.top && rect.top < bounds.bottom;
    });
    return row
        ? {
              id: row.dataset.messageId,
              top: row.getBoundingClientRect().top - bounds.top,
          }
        : null;
}
async function preserveHistoryPosition(
    anchor: ReturnType<typeof captureHistoryPosition>,
) {
    const epoch = historyEpoch;
    restoringHistoryPosition = true;
    await nextTick();
    if (epoch !== historyEpoch) return;
    const element = messagesElement.value;
    const row =
        element &&
        anchor &&
        Array.from(
            element.querySelectorAll<HTMLElement>('[data-message-id]'),
        ).find((item) => item.dataset.messageId === anchor.id);
    if (element && row && anchor)
        element.scrollTop +=
            row.getBoundingClientRect().top -
            element.getBoundingClientRect().top -
            anchor.top;
    // Programmatic restoration must not acknowledge unread messages through the scroll handler.
    requestAnimationFrame(() =>
        requestAnimationFrame(() => {
            if (epoch === historyEpoch) restoringHistoryPosition = false;
        }),
    );
}
async function readHistory(sync = false, fromSync = false) {
    if (historyWindowShifted && !sync && !fromSync) return;
    if (!selected.value) return;
    const generation = ++historyGeneration;
    const target = selected.value;
    const workspaceId = workspace.value.id;
    const shouldFollow = renderedThreadId !== target.id || isAtLatest.value;
    const initial = renderedThreadId !== target.id;
    historyError.value = false;
    if (initial) {
        applyHistoryState({});
        olderHistoryError.value = false;
        historyLoading.value = true;
        historyError.value = false;
    }
    const key = cacheKey(`history:${target.id}`);
    let completed = false;
    if (!fromSync)
        await cacheGet<{
            data: Message[];
            next_cursor: string | null;
            window_cursor?: string | null;
        }>(key).then(async (cached) => {
            if (
                !cached ||
                completed ||
                generation !== historyGeneration ||
                selected.value?.id !== target.id ||
                workspace.value.id !== workspaceId
            )
                return;
            messages.value = mergeChatMessages(cached.data, messages.value);
            renderedThreadId = target.id;
            if (initial) {
                historyNextCursor.value = cached.next_cursor;
                historyWindowCursor = cached.window_cursor ?? null;
            }
            historyLoading.value = false;
            await nextTick();
            if (
                selected.value?.id === target.id &&
                generation === historyGeneration
            )
                restoreHistoryPosition();
        });
    if (
        generation !== historyGeneration ||
        selected.value?.id !== target.id ||
        workspace.value.id !== workspaceId
    )
        return;
    try {
        const params = new URLSearchParams();
        if (sync) params.set('sync', '1');
        if ((fromSync || initial) && historyWindowCursor)
            params.set('window_cursor', historyWindowCursor);
        const history = await api(
            `${root()}/conversations/${target.id}/messages${params.size ? '?' + params : ''}`,
        );
        if (
            workspace.value.id !== workspaceId ||
            generation !== historyGeneration
        )
            return;
        completed = true;
        if (history.data.length <= 100)
            void cachePut(key, {
                data: (history.data as Message[]).map(
                    ({ media_url, object_url, media_loading, ...message }) =>
                        message,
                ),
                next_cursor: history.next_cursor ?? null,
                window_cursor: history.window_cursor ?? null,
            });
        const pendingForThread = pendingMedia.value.filter(
            (message: any) =>
                message.thread_id === target.id && message.track_id,
        );
        const correlated = realtimeEnabled
            ? []
            : await Promise.all(
                  pendingForThread.map(async (message: any) => {
                      try {
                          return (
                              await api(
                                  `${root()}/conversations/${target.id}/messages?track_id=${encodeURIComponent(message.track_id)}`,
                              )
                          ).data as Message[];
                      } catch {
                          return [];
                      }
                  }),
              );
        if (
            workspace.value.id !== workspaceId ||
            generation !== historyGeneration
        )
            return;
        const available = mergeChatMessages<Message>(
            // A complete interval also removes aliases merged by the history job.
            // Pending sends are restored below; concurrent live events are merged here.
            !fromSync &&
                !params.has('window_cursor') &&
                renderedThreadId === target.id
                ? messages.value
                : [],
            [
                ...history.data,
                ...(realtimeEnabled ? liveMessages.get(target.id) || [] : []),
                ...correlated.flat(),
            ],
        );
        for (const message of available) {
            if (realtimeEnabled)
                message.status = nextMessageStatus(
                    message.status,
                    liveStatuses.get(message.id) ||
                        liveStatuses.get(message.whatsapp_id || ''),
                );
            const cached = mediaCache.get(message.media_endpoint || '');
            if (cached) {
                message.media_url = cached.url;
                message.media_unavailable = cached.unavailable;
                message.media_error = !!cached.retryAt;
            }
            message.media_loading = loadingMedia.has(
                message.media_endpoint || '',
            );
            if (
                ['queued', 'pending', 'confirmation_pending'].includes(
                    message.status || '',
                )
            ) {
                message.sending_status = 'confirmation_pending';
                const pending = pendingForThread.find(
                    (item) =>
                        item.track_id === message.track_id ||
                        item.id === message.id,
                );
                if (pending?.object_url) {
                    message.media_url ||= pending.object_url;
                    message.is_audio ||= pending.is_audio;
                    message.is_voice ||= pending.is_voice;
                    message.is_image ||= pending.is_image;
                }
            } else if (
                ['failed', 'canceled', 'cancelled', 'deferred'].includes(
                    message.status || '',
                )
            ) {
                message.sending_status = 'failed';
            }
        }
        for (const pending of pendingForThread) {
            const match = available.find(
                (item) =>
                    item.track_id === pending.track_id ||
                    item.id === pending.id,
            );
            if (
                match &&
                !['queued', 'pending', 'confirmation_pending'].includes(
                    match.status || '',
                )
            )
                releasePending(pending.track_id!);
        }
        if (
            selected.value?.id !== target.id ||
            generation !== historyGeneration
        )
            return;
        const previousMessageKeys = new Set(
            messages.value.map(
                (message) => `${message.track_id || ''}:${message.id}`,
            ),
        );
        const optimistic = pendingMedia.value.filter(
            (message: any) => message.thread_id === target.id,
        );
        const known = new Set(
            available.map(
                (message) => `${message.track_id || ''}:${message.id}`,
            ),
        );
        const anchor = fromSync ? captureHistoryPosition() : null;
        messages.value = [
            ...available,
            ...optimistic.filter(
                (message: any) =>
                    !available.some(
                        (item) =>
                            item.track_id === message.track_id ||
                            item.id === message.id,
                    ) && !known.has(`${message.track_id || ''}:${message.id}`),
            ),
        ];
        if (
            fromSync &&
            (history.window_shifted || messages.value.length > 1000)
        ) {
            historyWindowShifted = true;
            isAtLatest.value = false;
            hasNewMessages.value = true;
            messages.value = messages.value.slice(0, 1000);
        }
        if (!fromSync)
            historyReadVersion.value = Number.isInteger(history.read_version)
                ? history.read_version
                : null;
        const hasNewInbound = available.some(
            (message) =>
                !message.from_me &&
                !previousMessageKeys.has(
                    `${message.track_id || ''}:${message.id}`,
                ),
        );
        if (
            !fromSync &&
            renderedThreadId === target.id &&
            !shouldFollow &&
            hasNewInbound
        )
            hasNewMessages.value = true;
        renderedThreadId = target.id;
        applyHistoryState(history);
        if (initial || fromSync) {
            historyNextCursor.value = history.next_cursor ?? null;
            historyWindowCursor = history.window_cursor ?? null;
        }
        if (fromSync) await preserveHistoryPosition(anchor);
        else await nextTick();
        if (!fromSync) {
            if (initial) restoreHistoryPosition();
            else if (shouldFollow) scrollToLatest();
            else updateLatestPosition();
        }
    } catch (error: any) {
        if ([401, 403, 404].includes(error?.status)) {
            completed = true;
            historyLoading.value = false;
            forgetConversation(target.id);
            void clearChatCache();
            return;
        }

        if (
            selected.value?.id === target.id &&
            workspace.value.id === workspaceId &&
            generation === historyGeneration
        ) {
            if (initial && renderedThreadId !== target.id)
                messages.value = pendingMedia.value.filter(
                    (message) => message.thread_id === target.id,
                );
            historyError.value = true;
            historyLimited.value = false;
            if (renderedThreadId !== target.id) historyNextCursor.value = null;
            historyReadVersion.value = null;
        }
    }
    if (selected.value?.id === target.id && generation === historyGeneration) {
        historyLoading.value = false;
        contactForm.display_name = target.contact.display_name ?? '';
        contactForm.email = target.contact.email ?? '';
        contactForm.cpf = target.contact.cpf ?? '';
    }
}
async function loadOlderMessages() {
    if (loadingOlder.value) return;
    const epoch = historyEpoch;
    loadingOlder.value = true;
    try {
        await queueHistoryRead(readOlderMessages);
    } finally {
        if (epoch === historyEpoch) loadingOlder.value = false;
    }
}
async function readOlderMessages() {
    if (!selected.value || historyNextCursor.value === null) return;
    const targetId = selected.value.id;
    const workspaceId = workspace.value.id;
    const generation = historyGeneration;
    const cursor = historyNextCursor.value;
    const element = messagesElement.value;
    const previousHeight = element?.scrollHeight ?? 0;
    try {
        const history = await api(
            `${root()}/conversations/${targetId}/messages?cursor=${encodeURIComponent(cursor)}`,
        );
        if (
            selected.value?.id !== targetId ||
            workspace.value.id !== workspaceId ||
            generation !== historyGeneration
        )
            return;
        const combined = mergeChatMessages(messages.value, history.data || []);
        olderHistoryError.value = false;
        applyHistoryState(history);
        if (combined.length > 1000) {
            historyWindowShifted = true;
            isAtLatest.value = false;
            hasNewMessages.value = true;
        }
        messages.value = combined.slice(0, 1000);
        historyNextCursor.value = history.next_cursor ?? null;
        historyWindowCursor = history.window_cursor ?? null;
        await nextTick();
        if (element) element.scrollTop += element.scrollHeight - previousHeight;
    } catch {
        if (selected.value?.id === targetId && generation === historyGeneration)
            olderHistoryError.value = true;
    }
}
function restoreHistoryPosition() {
    const element = messagesElement.value;
    if (!element || !selected.value) return;
    try {
        const top = sessionStorage.getItem(
            `${navigationKey}:scroll:${selected.value.id}`,
        );
        if (top !== null) {
            element.scrollTop = Number(top);
            updateLatestPosition();
            return;
        }
    } catch {
        /* Use the latest messages when storage is unavailable. */
    }
    scrollToLatest();
}
function updateLatestPosition() {
    if (restoringHistoryPosition || historyRefreshing.value) return;
    const element = messagesElement.value;
    if (!element) return;
    isAtLatest.value =
        !historyWindowShifted &&
        element.scrollHeight - element.scrollTop - element.clientHeight <= 48;
    try {
        if (selected.value)
            sessionStorage.setItem(
                `${navigationKey}:scroll:${selected.value.id}`,
                String(element.scrollTop),
            );
    } catch {
        /* Scroll restoration is best effort. */
    }
    if (isAtLatest.value) {
        hasNewMessages.value = false;
        markVisibleConversationRead();
    }
}
function scrollToLatest() {
    if (historyWindowShifted) {
        historyWindowShifted = false;
        historyWindowCursor = null;
        if (selected.value)
            forgetChatCache(cacheKey(`history:${selected.value.id}`));
        messages.value = [];
        renderedThreadId = null;
        void loadHistory(false)
            .then(() => nextTick())
            .then(scrollToLatest);
        return;
    }
    const element = messagesElement.value;
    if (!element) return;
    element.scrollTop = element.scrollHeight;
    isAtLatest.value = true;
    hasNewMessages.value = false;
    markVisibleConversationRead();
}
function retryReadFromLatestButton() {
    lastReadAttempt = null;
    scrollToLatest();
}
async function markVisibleConversationRead() {
    const target = selected.value;
    const version = historyReadVersion.value;
    const workspaceId = workspace.value.id;
    if (
        !target ||
        version === null ||
        target.unread_count < 1 ||
        (window.matchMedia('(max-width: 1023px)').matches &&
            mobilePane.value !== 'chat') ||
        document.visibilityState !== 'visible' ||
        !isAtLatest.value
    )
        return;
    const attemptKey = `${workspace.value.id}:${target.id}:${version}`;
    if (lastReadAttempt === attemptKey) return;
    lastReadAttempt = attemptKey;
    try {
        const result = await api(`${root()}/conversations/${target.id}/read`, {
            method: 'POST',
            body: JSON.stringify({ read_version: version }),
        });
        if (
            workspace.value.id !== workspaceId ||
            selected.value?.id !== target.id ||
            Number(result.data?.unread_version) < version
        )
            return;
        target.unread_count = result.data.unread_count;
        target.unread_version = result.data.unread_version;
        const listed = threads.value.find((thread) => thread.id === target.id);
        if (listed) {
            listed.unread_count = result.data.unread_count;
            listed.unread_version = result.data.unread_version;
        }
    } catch {
        // Keep the dot; a new visit to the latest messages can retry once.
    }
}
async function refreshConnection() {
    try {
        const result = await api(`${root()}/uazapi/connection`);
        connection.value = result.data;
    } catch {
        /* keep the last known provider status */
    }
}
async function action(kind: string) {
    if (!selected.value || busy.value) return;
    if (
        kind === 'finish' &&
        !(await confirm(
            'Finalizar remove o responsável atual e libera a automação para novos gatilhos. Deseja continuar?',
            'Finalizar atendimento',
        ))
    )
        return;
    busy.value = true;
    try {
        await api(`${root()}/conversations/${selected.value.id}/${kind}`, {
            method: 'POST',
            body: '{}',
        });
        await loadThreads();
    } catch (error: any) {
        await alert(error.message);
        await loadThreads();
    } finally {
        busy.value = false;
    }
}
async function assignContact() {
    if (!selected.value || !assignUserId.value || busy.value) return;
    busy.value = true;
    try {
        await api(`${root()}/conversations/${selected.value.id}/assign`, {
            method: 'POST',
            body: JSON.stringify({ user_id: Number(assignUserId.value) }),
        });
        await loadThreads();
    } catch (error: any) {
        await alert(error.message);
        await loadThreads();
    } finally {
        busy.value = false;
    }
}
async function sendMessage(event?: Event) {
    event?.preventDefault();
    if (!selected.value || !draft.value.trim() || composerBlocked.value) return;
    const threadId = selected.value.id;
    const workspaceId = workspace.value.id;
    const text = draft.value;
    const trackId = crypto.randomUUID();
    const optimistic = reactive<Message>({
        id: trackId,
        track_id: trackId,
        thread_id: threadId,
        from_me: true,
        type: 'text',
        text,
        timestamp: new Date().toISOString(),
        sending_status: 'sending',
    });
    if (realtimeEnabled) {
        pendingMedia.value.push(optimistic);
        messages.value.push(optimistic);
    }
    busy.value = true;
    try {
        const sent = await api(`${root()}/conversations/${threadId}/send`, {
            method: 'POST',
            body: JSON.stringify({
                text,
                track_id: trackId,
            }),
        });
        if (workspace.value.id !== workspaceId) return;
        if (selected.value?.id === threadId && draft.value === text)
            draft.value = '';
        else {
            try {
                if (sessionStorage.getItem(draftKey(threadId)) === text)
                    sessionStorage.removeItem(draftKey(threadId));
            } catch {
                /* Storage unavailable. */
            }
            if (memoryDrafts.get(draftKey(threadId)) === text)
                memoryDrafts.delete(draftKey(threadId));
        }
        if (realtimeEnabled) {
            optimistic.sending_status =
                sent.data?.status === 'confirmation_pending'
                    ? 'confirmation_pending'
                    : sent.data?.status === 'pending' ||
                        sent.data?.status === 'running'
                      ? 'sending'
                      : 'sent';
            if (sent.data?.message)
                receiveChat({
                    type: 'message.received',
                    workspace_id: workspaceId,
                    thread_id: threadId,
                    data: sent.data.message,
                });
            await loadThreads();
        } else {
            await loadHistory();
            await loadThreads();
        }
    } catch (error: any) {
        if (realtimeEnabled)
            optimistic.sending_status =
                error.status >= 400 && error.status < 500
                    ? 'failed'
                    : 'confirmation_pending';
        await alert(error.message);
        await loadThreads();
    } finally {
        busy.value = false;
    }
}
async function sendFile(event: Event) {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0];
    if (!file || !selected.value || composerBlocked.value) {
        input.value = '';
        return;
    }
    try {
        await sendAttachment(file);
    } finally {
        input.value = '';
    }
}
async function sendVoice() {
    if (
        !voiceBlob.value ||
        voiceState.value !== 'preview' ||
        busy.value ||
        !canRecord.value
    )
        return;
    const recording = voiceBlob.value;
    const duration = voiceSeconds.value;
    const extension = recording.type.includes('webm')
        ? 'webm'
        : recording.type.includes('ogg')
          ? 'ogg'
          : 'm4a';
    const file = new File([recording], `mensagem-de-voz.${extension}`, {
        type: recording.type,
    });
    discardVoice();
    await sendAttachment(file, true, duration);
}
async function sendAttachment(file: File, voice = false, duration?: number) {
    if (!selected.value) return;
    const threadId = selected.value.id;
    const workspaceId = workspace.value.id;
    const endpoint = `${root()}/conversations/${threadId}/send`;
    const trackId = crypto.randomUUID();
    const image = file.type.startsWith('image/');
    const preview = image || voice ? URL.createObjectURL(file) : undefined;
    const optimistic = reactive<Message>({
        id: trackId,
        track_id: trackId,
        thread_id: threadId,
        from_me: true,
        type: voice
            ? 'ptt'
            : image
              ? 'image'
              : file.type.startsWith('video/')
                ? 'video'
                : 'document',
        is_image: image,
        is_audio: voice,
        is_voice: voice,
        mime_type: file.type,
        duration_seconds: duration,
        text: '',
        caption: '',
        media_url: preview,
        object_url: preview,
        timestamp: new Date().toISOString(),
        sending_status: 'sending',
    });
    pendingMedia.value.push(optimistic);
    messages.value.push(optimistic);
    const body = new FormData();
    body.append('file', file);
    body.append('track_id', trackId);
    if (voice) body.append('media_type', 'voice');
    busy.value = true;
    try {
        const result = await api(endpoint, { method: 'POST', body });
        optimistic.sending_status =
            result.data.status === 'confirmation_pending'
                ? 'confirmation_pending'
                : result.data.status === 'pending' ||
                    result.data.status === 'running'
                  ? 'sending'
                  : 'sent';
        if (result.data.message) {
            // Keep the local preview until a playable provider URL is available.
            const localUrl = optimistic.object_url;
            Object.assign(optimistic, result.data.message, {
                thread_id: threadId,
                track_id: result.data.track_id || trackId,
                media_url: result.data.message.media_url || localUrl,
            });
            if (localUrl && result.data.message.media_url)
                revokeObjectUrl(optimistic);
        }
        if (workspace.value.id === workspaceId) {
            if (!realtimeEnabled && selected.value?.id === threadId)
                await loadHistory();
            await loadThreads();
        }
    } catch (error: any) {
        const rejected =
            error.data?.status === 'failed' ||
            (error.status >= 400 && error.status < 500);
        optimistic.sending_status = rejected
            ? 'failed'
            : 'confirmation_pending';
        if (workspace.value.id === workspaceId) {
            await alert(
                rejected
                    ? error.message
                    : `${error.message} A confirmação poderá ser consultada no histórico. Não envie novamente enquanto aguarda.`,
            );
            await loadThreads();
        }
    } finally {
        busy.value = false;
    }
}
async function saveContact() {
    if (!selected.value) return;
    try {
        await api(`${root()}/conversations/${selected.value.id}/contact`, {
            method: 'PUT',
            body: JSON.stringify(contactForm),
        });
        await loadThreads();
    } catch (error: any) {
        await alert(error.message);
    }
}
function resetPauseForm() {
    pauseFormOpen.value = false;
    pauseForm.choice = '30m';
    pauseForm.date = '';
    pauseForm.time = '';
    automationError.value = '';
}
function openPauseForm() {
    resetPauseForm();
    pauseFormOpen.value = true;
    void focusAutomation('input[type="radio"]:checked');
}
async function changeAutomation(action: 'pause' | 'resume') {
    if (!selected.value || automationBusy.value) return;
    const target = selected.value;
    if (
        action === 'pause'
            ? !target.automation?.can_pause
            : !target.automation?.can_resume
    )
        return;
    const workspaceId = workspace.value.id;
    const isCurrent = () =>
        selected.value?.id === target.id && workspace.value.id === workspaceId;
    let succeeded = false;
    automationBusy.value = true;
    automationError.value = '';
    try {
        const result = await api(
            `/workspaces/${workspaceId}/conversations/${target.id}/automations/${action}`,
            {
                method: 'POST',
                body: JSON.stringify(action === 'pause' ? pausePayload() : {}),
            },
        );
        if (workspace.value.id === workspaceId) {
            const listed = threads.value.find(
                (thread) => thread.id === target.id,
            );
            if (listed) listed.automation = result.data.automation;
            if (isCurrent() && selected.value) {
                selected.value.automation = result.data.automation;
                resetPauseForm();
                succeeded = true;
            }
            await loadThreads();
        }
    } catch (error: any) {
        if (isCurrent()) {
            automationError.value =
                error.errors?.expires_at?.[0] || error.message;
            void focusAutomation('#automation-error');
        }
    } finally {
        automationBusy.value = false;
        if (succeeded && isCurrent())
            void focusAutomation('[data-automation-action]:not(:disabled)');
    }
}
async function addNote() {
    if (!selected.value || !noteDraft.value.trim()) return;
    try {
        await api(`${root()}/conversations/${selected.value.id}/notes`, {
            method: 'POST',
            body: JSON.stringify({ body: noteDraft.value }),
        });
        noteDraft.value = '';
        await loadThreads();
    } catch (error: any) {
        await alert(error.message);
    }
}
function previewText(thread: Thread) {
    const names: Record<string, string> = {
        image: 'Imagem',
        audio: 'Áudio',
        ptt: 'Áudio',
        video: 'Vídeo',
        document: 'Documento',
    };
    return (
        thread.last_message_preview ||
        names[thread.last_message_type || ''] ||
        'Mídia'
    );
}
function forgetConversation(id: number) {
    forgetChatCache(cacheKey(`history:${id}`));
    try {
        sessionStorage.removeItem(draftKey(id));
    } catch {
        /* Storage unavailable. */
    }
    memoryDrafts.delete(draftKey(id));
    liveMessages.delete(id);
    pendingMedia.value
        .filter((message) => message.thread_id === id)
        .forEach(revokeObjectUrl);
    pendingMedia.value = pendingMedia.value.filter(
        (message) => message.thread_id !== id,
    );
    for (const key of mediaCache.keys()) {
        if (key.includes(`/conversations/${id}/media/`)) {
            mediaCache.delete(key);
            renewedMedia.delete(key);
        }
    }
    threads.value = threads.value.filter((thread) => thread.id !== id);
    if (selected.value?.id === id) {
        resetHistoryRequests();
        liveStatuses.clear();
        draft.value = '';
        selected.value = null;
        messages.value = [];
        renderedThreadId = null;
    }
}
let accessInvalidated = false;
function invalidateChatAccess() {
    if (accessInvalidated) return;
    accessInvalidated = true;
    chatAllowed.value = false;
    resetHistoryRequests();
    searchGeneration++;
    listAbort?.abort();
    pendingMedia.value.forEach(revokeObjectUrl);
    pendingMedia.value = [];
    threads.value = [];
    selected.value = null;
    messages.value = [];
    liveMessages.clear();
    liveStatuses.clear();
    void clearChatCache().finally(() => window.location.reload());
}
function receiveChat(event: ChatUpdate) {
    if (accessInvalidated || event.workspace_id !== workspace.value.id) return;
    if (event.type === 'access.changed') {
        invalidateChatAccess();
        return;
    }
    if (event.type === 'history.sync_status') {
        if (event.thread_id === selected.value?.id)
            applyHistoryState(event.data);
        return;
    }
    if (event.type === 'history.synced') {
        if (event.thread_id) {
            forgetChatCache(cacheKey(`history:${event.thread_id}`));
            if (event.thread_id === selected.value?.id) {
                applyHistoryState(event.data);
                refreshSyncedHistory();
            }
        }
        return;
    }
    if (event.type === 'conversation.invalidate') {
        if (event.thread_id === selected.value?.id) void loadThreads();
        return;
    }
    if (event.type === 'connection.changed') {
        const wasConnected = connection.value?.status === 'connected';
        connection.value = { ...connection.value, ...event.data };
        if (!wasConnected && connection.value?.status === 'connected')
            void loadThreads();
        return;
    }
    if (event.type === 'conversation.removed') {
        resetHistoryRequests();
        searchGeneration++;
        listAbort?.abort();
        forgetConversation(event.data.id);
        void clearChatCache();
        return;
    }
    if (event.type === 'conversation.changed') {
        const incoming = event.data as Thread;
        if (incoming.contact.avatar_url)
            contactAvatars[incoming.id] = incoming.contact.avatar_url;
        const current = threads.value.find(
            (thread) => thread.id === incoming.id,
        );
        if ((current?.revision || 0) > (incoming.revision || 0)) return;
        if (search.value && /\d/.test(search.value)) {
            void loadThreads();
            return;
        }
        const inboundAt = Date.parse(incoming.last_inbound_at || '');
        const activeWindow =
            Number.isFinite(inboundAt) && inboundAt > Date.now() - 86400000;
        const matches =
            (window24h.value === 'all' ||
                (window24h.value === 'active'
                    ? activeWindow
                    : !activeWindow)) &&
            (assignment.value !== 'mine' ||
                incoming.assigned_to?.id === me.value?.id) &&
            (assignment.value !== 'unassigned' || !incoming.assigned_to) &&
            (statusFilter.value !== 'open' ||
                ['open', 'in_progress'].includes(incoming.status)) &&
            (appliedTagIds.value.length === 0 ||
                (incoming.tags ?? incoming.contact.tags ?? []).some((tag) =>
                    appliedTagIds.value.includes(tag.id),
                )) &&
            (!search.value ||
                `${incoming.contact.display_name || ''} ${incoming.contact.phone || ''}`
                    .toLocaleLowerCase()
                    .includes(search.value.toLocaleLowerCase()));
        threads.value = threads.value.filter(
            (thread) => thread.id !== incoming.id,
        );
        if (matches) threads.value.push(incoming);
        threads.value.sort(
            (a, b) =>
                (Date.parse(b.last_message_at || '') || 0) -
                    (Date.parse(a.last_message_at || '') || 0) || b.id - a.id,
        );
        void cachePut(listCacheKey(), {
            data: threads.value,
            next_cursor: nextCursor.value,
        });
        if (window24h.value !== 'all') scheduleWindowRevalidation();
        if (selected.value?.id === incoming.id) {
            selected.value = { ...selected.value, ...incoming };
            historyReadVersion.value = incoming.unread_version;
        }
        return;
    }
    if (
        event.type === 'message.received' &&
        event.thread_id !== selected.value?.id &&
        event.thread_id
    ) {
        const key = cacheKey(`history:${event.thread_id}`);
        void cacheGet<{ data: Message[]; next_cursor: string | null }>(
            key,
        ).then((cached) => {
            if (cached)
                void cachePut(key, {
                    ...cached,
                    data: mergeChatMessages(cached.data, [
                        {
                            ...event.data,
                            media_url: null,
                            object_url: undefined,
                            media_loading: false,
                        } as Message,
                    ]).slice(-100),
                });
        });
    }
    if (
        event.type === 'message.received' &&
        event.thread_id === selected.value?.id
    ) {
        const message = event.data as Message;
        const buffer = liveMessages.get(event.thread_id!) || [];
        const same = (item: Message) => sameChatMessage(item, message);
        liveMessages.set(
            event.thread_id!,
            [...buffer.filter((item) => !same(item)), message].slice(-100),
        );
        const existing = messages.value.find(same);
        if (existing) {
            const localUrl = existing.media_url;
            const status = nextMessageStatus(existing.status, message.status);
            Object.assign(existing, message, { status });
            if (
                !['pending', 'queued', 'confirmation_pending'].includes(
                    message.status || '',
                )
            )
                existing.sending_status = ['failed', 'deferred'].includes(
                    message.status || '',
                )
                    ? 'failed'
                    : 'sent';
            existing.media_url ||= localUrl;
        } else
            messages.value = mergeChatMessages(messages.value, [message]).slice(
                historyWindowShifted ? 0 : -1000,
                historyWindowShifted ? 1000 : undefined,
            );
        if (message.track_id && (!existing?.object_url || message.media_url))
            releasePending(message.track_id);
        if (isAtLatest.value) {
            messages.value = messages.value.slice(-1000);
            void nextTick().then(scrollToLatest);
        } else if (!message.from_me) hasNewMessages.value = true;
        return;
    }
    if (
        event.type === 'message.status' &&
        event.thread_id === selected.value?.id
    ) {
        for (const id of event.data.ids as string[]) {
            const previous =
                liveStatuses.get(id) ||
                messages.value.find(
                    (message) =>
                        message.id === id || message.whatsapp_id === id,
                )?.status ||
                '';
            const status = nextMessageStatus(previous, event.data.status)!;
            liveStatuses.set(id, status);
            if (liveStatuses.size > 500)
                liveStatuses.delete(liveStatuses.keys().next().value!);
            for (const message of messages.value)
                if (message.id === id || message.whatsapp_id === id)
                    message.status = status;
        }
        return;
    }
}
async function loadMoreChats() {
    if (loadingThreads.value) return;
    if (nextCursor.value) await loadThreads(true);
}
function onListScroll(event: Event) {
    const element = event.target as HTMLElement;
    try {
        sessionStorage.setItem(
            `${navigationKey}:list-scroll`,
            String(element.scrollTop),
        );
    } catch {
        /* Storage unavailable. */
    }
    if (element.scrollHeight - element.scrollTop - element.clientHeight < 120)
        void loadMoreChats();
}
function choose(thread: Thread, openMobile = true) {
    resetHistoryRequests();
    historyWindowShifted = false;
    renderedThreadId = null;
    pendingThreadId.value = null;
    selected.value = thread;
    try {
        sessionStorage.setItem(
            `chait-draft-contact:${me.value.id}:${workspace.value.id}:${thread.id}`,
            String(thread.contact.id),
        );
    } catch {
        /* Storage unavailable. */
    }
    try {
        draft.value =
            sessionStorage.getItem(draftKey(thread.id)) ||
            memoryDrafts.get(draftKey(thread.id)) ||
            '';
    } catch {
        draft.value = memoryDrafts.get(draftKey(thread.id)) || '';
    }
    historyNextCursor.value = null;
    liveMessages.clear();
    liveStatuses.clear();
    messages.value = pendingMedia.value.filter(
        (message) => message.thread_id === thread.id,
    );
    if (realtimeEnabled) liveMessages.delete(thread.id);
    if (openMobile) mobilePane.value = 'chat';
    isAtLatest.value = true;
    hasNewMessages.value = false;
    historyReadVersion.value = null;
    lastReadAttempt = null;
    void loadHistory(true);
    loadAvatar(thread);
}
async function loadAvatar(thread: Thread, refresh = false) {
    const forceRefresh = refresh || avatarRetries.has(thread.id);
    if (avatarLoaded.has(thread.id) && !forceRefresh) return;
    if (thread.contact.avatar_url && !forceRefresh) {
        avatarLoaded.add(thread.id);
        contactAvatars[thread.id] = thread.contact.avatar_url;
        return;
    }
    if (realtimeEnabled && !realtimeConnected.value) return;
    avatarLoaded.add(thread.id);
    try {
        const result = await api(
            `${root()}/conversations/${thread.id}/avatar${forceRefresh ? '?refresh=1' : ''}`,
        );
        contactAvatars[thread.id] = result.data.url || null;
    } catch {
        avatarLoaded.delete(thread.id);
        contactAvatars[thread.id] = null;
    }
}
function avatarError(thread: Thread) {
    contactAvatars[thread.id] = null;
    if (avatarRetries.has(thread.id)) return;
    avatarRetries.add(thread.id);
    avatarLoaded.delete(thread.id);
    loadAvatar(thread, true);
}
function messageAvatar(thread: Thread) {
    return thread.id in contactAvatars
        ? contactAvatars[thread.id]
        : (thread.contact.avatar_url ?? null);
}
function revokeObjectUrl(message: Message) {
    if (message.object_url) URL.revokeObjectURL(message.object_url);
    message.object_url = undefined;
}
function releasePending(trackId: string) {
    const message = pendingMedia.value.find(
        (item) => item.track_id === trackId,
    );
    if (message) revokeObjectUrl(message);
    pendingMedia.value = pendingMedia.value.filter(
        (item) => item.track_id !== trackId,
    );
}
function rememberMedia(
    key: string,
    value: { url: string | null; unavailable: boolean; retryAt?: number },
) {
    mediaCache.delete(key);
    mediaCache.set(key, value);
    if (mediaCache.size > 500)
        mediaCache.delete(mediaCache.keys().next().value!);
}
async function renewMedia(message: Message, renewal = true) {
    const requestedThreadId = selected.value?.id;
    const requestedWorkspaceId = workspace.value.id;
    const stillVisible = () =>
        selected.value?.id === requestedThreadId &&
        workspace.value.id === requestedWorkspaceId;
    const key = message.media_endpoint;
    if (!key) {
        if (renewal) {
            message.media_url = null;
            message.media_unavailable = true;
        }
        return;
    }
    if (
        loadingMedia.has(key) ||
        (mediaCache.get(key)?.retryAt || 0) > Date.now()
    )
        return;
    if (!renewal) renewedMedia.delete(key);
    if (renewal && renewedMedia.has(key)) {
        message.media_error = true;
        message.media_url = null;
        rememberMedia(key, {
            url: null,
            unavailable: false,
            retryAt: Date.now() + 5000,
        });
        return;
    }
    if (renewal) renewedMedia.add(key);
    if (renewedMedia.size > 500)
        renewedMedia.delete(renewedMedia.values().next().value!);
    loadingMedia.add(key);
    message.media_loading = true;
    try {
        const result = await api(key);
        if (!stillVisible()) return;
        rememberMedia(key, {
            url: result.data.url || null,
            unavailable: !result.data.url,
        });
    } catch (error: any) {
        if (stillVisible())
            rememberMedia(
                key,
                error.status === 410
                    ? { url: null, unavailable: true }
                    : {
                          url: null,
                          unavailable: false,
                          retryAt: Date.now() + 5000,
                      },
            );
    } finally {
        loadingMedia.delete(key);
        // Polling may have replaced the object while the download was running.
        for (const item of [
            message,
            ...messages.value.filter((item) => item.media_endpoint === key),
        ]) {
            const cached = mediaCache.get(key);
            item.media_url = cached?.url || null;
            item.media_unavailable = cached?.unavailable ?? false;
            item.media_error = !!cached?.retryAt;
            item.media_loading = false;
        }
    }
}
function queueImage(message: Message | null) {
    const key = message?.media_endpoint;
    if (
        !message ||
        !key ||
        message.media_url ||
        message.media_unavailable ||
        message.media_error ||
        loadingMedia.has(key)
    )
        return;
    imageQueue.set(key, message);
    drainImages();
}
function drainImages() {
    while (loadingMedia.size < 2 && imageQueue.size) {
        const [key, message] = imageQueue.entries().next().value!;
        imageQueue.delete(key);
        if (!visibleImages.has(key)) continue;
        void renewMedia(message, false).finally(drainImages);
    }
}
const vMedia: Directive<HTMLElement, Message | null> = {
    mounted(element, binding) {
        if (!binding.value?.media_endpoint) return;
        (element as any).__mediaMessage = binding.value;
        const observer = new IntersectionObserver(
            ([entry]) => {
                const message = (element as any)
                    .__mediaMessage as Message | null;
                if (!message?.media_endpoint) return;
                const key = message.media_endpoint!;
                (element as any).__mediaVisible = entry.isIntersecting;
                if (entry.isIntersecting) {
                    visibleImages.add(key);
                    queueImage(message);
                } else {
                    visibleImages.delete(key);
                    imageQueue.delete(key);
                }
            },
            { root: messagesElement.value, rootMargin: '160px' },
        );
        observer.observe(element);
        (element as any).__mediaObserver = observer;
    },
    updated(element, binding) {
        const previous = (element as any).__mediaMessage as Message | undefined;
        if (
            previous?.media_endpoint !== binding.value?.media_endpoint &&
            previous?.media_endpoint
        ) {
            visibleImages.delete(previous.media_endpoint);
            imageQueue.delete(previous.media_endpoint);
        }
        (element as any).__mediaMessage = binding.value;
        if ((element as any).__mediaVisible && binding.value?.media_endpoint) {
            visibleImages.add(binding.value.media_endpoint);
            queueImage(binding.value);
        }
    },
    unmounted(element) {
        const key = ((element as any).__mediaMessage as Message | undefined)
            ?.media_endpoint;
        if (key) {
            visibleImages.delete(key);
            imageQueue.delete(key);
        }
        (element as any).__mediaObserver?.disconnect();
    },
};
function isAudio(message: Message) {
    return !!message.is_audio || /audio|ptt/i.test(message.type);
}
function durationLabel(seconds: number) {
    const whole = Math.floor(seconds);
    return `${Math.floor(whole / 60)}:${String(whole % 60).padStart(2, '0')}`;
}
function isImage(message: Message) {
    return !!message.is_image || /image|photo/i.test(message.type);
}
const vAvatar: Directive<HTMLElement, Thread> = {
    mounted(element, binding) {
        (element as any).__avatarThread = binding.value.id;
        const observer = new IntersectionObserver(
            (entries) => {
                if (entries.some((entry) => entry.isIntersecting)) {
                    visibleAvatars.add(binding.value.id);
                    void loadAvatar(binding.value);
                    observer.disconnect();
                }
            },
            { rootMargin: '80px' },
        );
        observer.observe(element);
        (element as any).__avatarObserver = observer;
    },
    updated(element, binding) {
        if (binding.value.id !== binding.oldValue?.id) {
            if (binding.oldValue) visibleAvatars.delete(binding.oldValue.id);
            (element as any).__avatarThread = binding.value.id;
            visibleAvatars.add(binding.value.id);
            void loadAvatar(binding.value);
        }
    },
    unmounted(element) {
        const thread = (element as any).__avatarThread as number | undefined;
        if (thread) visibleAvatars.delete(thread);
        (element as any).__avatarObserver?.disconnect();
    },
};
function initials(name?: string | null) {
    return (name || '?')
        .split(/\s+/)
        .slice(0, 2)
        .map((x) => x[0])
        .join('')
        .toUpperCase();
}

function toggleContactProfile() {
    if (window.matchMedia('(max-width: 1023px)').matches) {
        mobilePane.value = 'profile';
        return;
    }

    profileCollapsed.value = !profileCollapsed.value;
}
function time(value?: string | null) {
    return value
        ? new Intl.DateTimeFormat('pt-BR', {
              hour: '2-digit',
              minute: '2-digit',
          }).format(new Date(value))
        : '';
}
function messageDate(value?: string | null) {
    return formatMessageDate(value, displayNow.value);
}
function statusBadge(thread: Thread) {
    if (thread.status === 'completed')
        return { label: 'Finalizado', className: 'bot-active' };
    if (thread.status === 'in_progress')
        return { label: 'Em atendimento', className: 'humanized' };
    if (thread.status === 'open')
        return { label: 'Aguardando responsável', className: 'bot-paused' };
    const automation = thread.automation;
    if (
        connection.value?.status !== 'connected' ||
        !automation ||
        automation.state === 'unavailable'
    ) {
        return null;
    }
    if (automation.pause_reasons.includes('human')) {
        return { label: 'Humanizado', className: 'humanized' };
    }
    if (automation.state === 'paused') {
        return { label: 'Bot pausado', className: 'bot-paused' };
    }
    if (automation.state === 'allowed') {
        return { label: 'Bot ativo', className: 'bot-active' };
    }
    return null;
}
const canCompose = computed(
    () =>
        !!page.props.canActOnChat &&
        !!selected.value &&
        (!selected.value.assigned_to ||
            selected.value.assigned_to.id === me.value?.id),
);
const canRecord = computed(
    () =>
        canCompose.value &&
        connection.value?.status === 'connected' &&
        connection.value.provider_available !== false &&
        !busy.value,
);
const humanStatus = computed(() => {
    switch (selected.value?.status) {
        case 'open':
            return 'Aberto';
        case 'in_progress':
            return 'Em atendimento';
        case 'completed':
            return 'Finalizado';
        default:
            return 'Automação';
    }
});
watch(
    () => selected.value?.id,
    () => {
        assignUserId.value = '';
    },
);
const recordingContext = computed(() =>
    selected.value ? `${workspace.value.id}:${selected.value.id}` : null,
);
const {
    state: voiceState,
    seconds: voiceSeconds,
    blob: voiceBlob,
    previewUrl: voicePreviewUrl,
    error: voiceError,
    active: voiceActive,
    start: startVoice,
    stop: stopVoice,
    discard: discardVoice,
} = useVoiceRecorder(canRecord, recordingContext);
const composerBlocked = computed(
    () => busy.value || voiceActive.value || !canRecord.value,
);
const flowPickerOpen = ref(false);
const flowOptions = ref<{ id: number; name: string }[]>([]);
const loadingFlows = ref(false);
const startingFlow = ref(false);
const flowError = ref('');
const flowBlockReason = computed(() => {
    const reasons = selected.value?.automation?.pause_reasons;
    if (reasons?.includes('human')) {
        return 'Finalize o atendimento humano antes de executar um fluxo.';
    }
    if (reasons?.includes('manual')) {
        return 'Retome a automação antes de executar um fluxo.';
    }
    return '';
});
watch([recordingContext, canCompose], () => {
    flowPickerOpen.value = false;
});
watch(flowPickerOpen, async (open, _, onCleanup) => {
    if (!open || !selected.value) return;
    const request = new AbortController();
    onCleanup(() => request.abort());
    flowOptions.value = [];
    flowError.value = '';
    loadingFlows.value = true;
    try {
        const result = await api(
            `${root()}/conversations/${selected.value.id}/flows`,
            { signal: request.signal },
        );
        if (!request.signal.aborted) flowOptions.value = result.data;
    } catch (error) {
        if (!request.signal.aborted) {
            flowError.value = (error as Error).message;
        }
    } finally {
        if (!request.signal.aborted) loadingFlows.value = false;
    }
});
async function startConversationFlow(flowId: number) {
    if (
        !selected.value ||
        composerBlocked.value ||
        flowBlockReason.value ||
        startingFlow.value
    ) {
        return;
    }
    const context = recordingContext.value;
    startingFlow.value = true;
    flowError.value = '';
    try {
        const result = await api(
            `${root()}/conversations/${selected.value.id}/flows`,
            { method: 'POST', body: JSON.stringify({ flow_id: flowId }) },
        );
        if (recordingContext.value === context) {
            flowPickerOpen.value = false;
            notify(
                result.data.already_running
                    ? 'Este fluxo já está em execução.'
                    : 'Fluxo iniciado.',
                { variant: 'success' },
            );
            void loadThreads();
        }
    } catch (error) {
        const failure = error as Error & { errors?: { flow_id?: string[] } };
        if (recordingContext.value === context) {
            const message = failure.errors?.flow_id?.[0] || failure.message;
            if (flowPickerOpen.value) flowError.value = message;
            else notify(message, { variant: 'error' });
        }
    } finally {
        startingFlow.value = false;
    }
}
watch(
    () => workspace.value.id,
    () => {
        resetHistoryRequests();
        for (const id of Object.keys(contactAvatars))
            delete contactAvatars[Number(id)];
        avatarLoaded.clear();
        avatarRetries.clear();
        visibleAvatars.clear();
        pendingMedia.value.forEach(revokeObjectUrl);
        pendingMedia.value = [];
        void clearChatCache();
        messages.value = [];
        selected.value = null;
        pendingThreadId.value = null;
        historyNextCursor.value = null;
        chatAllowed.value = false;
        chatAccessStatus.value = 'checking';
        void checkChatAccess();
        renderedThreadId = null;
        historyReadVersion.value = null;
        hasNewMessages.value = false;
        lastReadAttempt = null;
        liveMessages.clear();
        liveStatuses.clear();
        nextCursor.value = null;
        searchGeneration++;
        renewedMedia.clear();
        mediaCache.clear();
        imageQueue.clear();
        visibleImages.clear();
        void refreshConnection();
        void loadThreads();
    },
    { flush: 'sync' },
);
const realtimeInitialWaitOver = ref(false);
let realtimeInitialTimer: ReturnType<typeof setTimeout> | undefined;
const realtimeWarning = computed(
    () =>
        realtimeEnabled &&
        realtimeInitialWaitOver.value &&
        !realtimeConnected.value,
);
watch(realtimeConnected, (connected) => {
    if (connected) {
        realtimeInitialWaitOver.value = true;
        clearTimeout(realtimeInitialTimer);
    }
});
watch(realtimeConnected, (connected) => {
    if (!connected) return;
    for (const id of visibleAvatars) {
        const thread = threads.value.find((item) => item.id === id);
        if (thread) void loadAvatar(thread);
    }
});
let windowRevalidationTimer: ReturnType<typeof setTimeout> | undefined;
function scheduleWindowRevalidation() {
    if (windowRevalidationTimer !== undefined || document.hidden) return;
    windowRevalidationTimer = setTimeout(() => {
        windowRevalidationTimer = undefined;
        refreshThreadList();
    }, 300);
}
watch([search, assignment, statusFilter, appliedTagIds, window24h], () => {
    searchGeneration++;
    nextCursor.value = null;
    clearTimeout(searchTimer);
    listAbort?.abort();
    searchTimer = setTimeout(() => {
        searchTimer = undefined;
        void loadThreads();
    }, 300);
});
watch(
    () => selected.value?.id,
    () => resetPauseForm(),
);
watch(
    () => selected.value?.automation?.can_pause,
    (canPause) => {
        if (!canPause) pauseFormOpen.value = false;
    },
);
watch(
    () => pauseForm.choice,
    () => {
        automationError.value = '';
    },
);
const { mobileChatDetail } = useNavigation();
watch(chatAllowed, (allowed) => {
    if (!allowed) mobilePane.value = 'list';
});
watch(
    () => chatAllowed.value && !!selected.value && mobilePane.value !== 'list',
    (detail) => {
        mobileChatDetail.value = detail;
    },
    { immediate: true },
);
watch(mobilePane, (pane) => {
    if (pane === 'chat') void nextTick().then(updateLatestPosition);
});
let listPositionRestored = false;
watch(threadsReady, async (ready) => {
    if (!ready || listPositionRestored) return;
    listPositionRestored = true;
    await nextTick();
    const list = document.querySelector<HTMLElement>('.thread-list');
    if (!list) return;
    let top = 0;
    try {
        top = Number(
            sessionStorage.getItem(`${navigationKey}:list-scroll`) || 0,
        );
    } catch {
        /* Storage unavailable. */
    }
    while (
        list.scrollHeight < top + list.clientHeight &&
        nextCursor.value &&
        !threadsError.value
    ) {
        const cursor = nextCursor.value;
        await loadThreads(true);
        await nextTick();
        if (cursor === nextCursor.value) break;
    }
    list.scrollTop = top;
});
let lastActivity = 0;
function recordActivity() {
    if (document.hidden || Date.now() - lastActivity < 60000) return;
    lastActivity = Date.now();
    void fetch(`${root()}/activity`, {
        method: 'POST',
        headers: { 'X-CSRF-TOKEN': csrf(), Accept: 'application/json' },
    });
}
onMounted(async () => {
    if (restoredNavigation.profileCollapsed === undefined) {
        const shell = document.querySelector('.chat-shell');
        profileCollapsed.value =
            window.innerWidth < 1024 ||
            (shell?.clientWidth ?? window.innerWidth - 240) < 930;
    }
    document.addEventListener('pointerdown', recordActivity, { passive: true });
    document.addEventListener('keydown', recordActivity);
    dateLabelTimer = window.setInterval(refreshDateLabels, 60000);
    document.addEventListener('visibilitychange', refreshDateLabels);
    if (realtimeEnabled) {
        realtimeInitialTimer = setTimeout(() => {
            realtimeInitialWaitOver.value = true;
        }, 10000);
        realtime = openChatRealtime(
            page.props.chatRealtime,
            page.props.currentUser.id,
            receiveChat,
        );
        watch(
            realtime.connected,
            (value) => (realtimeConnected.value = value),
            { immediate: true },
        );
    }
    await checkChatAccess();
    accessTimer = setInterval(() => void checkChatAccess(), 60000);
    await refreshConnection();
    if (!realtimeEnabled) {
        statusTimer = window.setInterval(refreshConnection, 60000);
        listTimer = window.setInterval(refreshThreadList, 30000);
    }
});
watch(
    [
        search,
        assignment,
        statusFilter,
        window24h,
        appliedTagIds,
        profileCollapsed,
        () => selected.value?.id,
    ],
    () => {
        try {
            sessionStorage.setItem(
                navigationKey,
                JSON.stringify({
                    threadId: selected.value?.id,
                    assignment: assignment.value,
                    status: statusFilter.value,
                    window_24h: window24h.value,
                    search: search.value,
                    tags: appliedTagIds.value,
                    profileCollapsed: profileCollapsed.value,
                }),
            );
        } catch {
            /* Navigation remains usable without storage. */
        }
    },
    { deep: true, flush: 'sync' },
);
onUnmounted(() => {
    clearTimeout(historySyncTimer);
    document.removeEventListener('pointerdown', recordActivity);
    document.removeEventListener('keydown', recordActivity);
    clearInterval(accessTimer);
    mobileChatDetail.value = false;
    clearTimeout(realtimeInitialTimer);
    window.clearInterval(dateLabelTimer);
    document.removeEventListener('visibilitychange', refreshDateLabels);
    window.clearInterval(statusTimer);
    window.clearInterval(listTimer);
    pendingMedia.value.forEach(revokeObjectUrl);
    imageQueue.clear();
    visibleImages.clear();
    clearTimeout(searchTimer);
    clearTimeout(windowRevalidationTimer);
    listAbort?.abort();
    realtime?.close();
});
</script>

<template>
    <Head title="Conversas" />
    <section
        v-if="!chatAllowed && chatAccessStatus === 'checking'"
        class="connection-setup"
    >
        <AppLoading label="Carregando conversas…" />
    </section>
    <section
        v-else-if="!chatAllowed"
        class="connection-setup"
        aria-labelledby="connection-setup-title"
        :aria-busy="accessChecking"
    >
        <div class="connection-setup-content">
            <div class="connection-setup-icon" aria-hidden="true">
                <MessagesSquare :size="28" />
            </div>
            <div role="status" aria-live="polite">
                <h1 id="connection-setup-title">
                    {{
                        chatAccessStatus === 'disconnected'
                            ? 'Conecte seu WhatsApp para começar'
                            : 'Estamos verificando sua conexão'
                    }}
                </h1>
                <p v-if="chatAccessStatus === 'disconnected'">
                    Para receber e responder mensagens, conecte o WhatsApp deste
                    workspace em Configurações.
                </p>
                <p v-else>
                    A confirmação da conexão está temporariamente indisponível.
                    Vamos verificar novamente automaticamente em instantes.
                </p>
            </div>
            <template v-if="chatAccessStatus === 'disconnected'">
                <p v-if="isAdmin" class="connection-setup-guidance">
                    Em Configurações → WhatsApp, toque em Conectar com QR Code e
                    siga as instruções.
                </p>
                <p v-else class="connection-setup-guidance">
                    Peça ao administrador do workspace para conectar o WhatsApp.
                </p>
            </template>
            <div class="connection-setup-actions">
                <Button
                    v-if="isAdmin && chatAccessStatus === 'disconnected'"
                    as-child
                >
                    <Link href="/settings/whatsapp">Conectar WhatsApp</Link>
                </Button>
                <AppButton
                    variant="secondary"
                    :loading="accessChecking"
                    @click="checkChatAccess"
                >
                    Verificar novamente
                </AppButton>
                <Button v-if="page.props.canViewLeads" variant="ghost" as-child>
                    <Link :href="`/workspaces/${workspace.id}/leads`">
                        Acessar Leads
                    </Link>
                </Button>
            </div>
        </div>
    </section>
    <div v-if="chatAllowed" class="connected-chat">
        <AppNotice v-if="draftStorageUnavailable" variant="warning"
            >O navegador não permitiu guardar o rascunho. Ele será mantido
            apenas durante esta navegação.</AppNotice
        >
        <AppNotice v-if="realtimeWarning" variant="warning">
            As atualizações em tempo real serão retomadas automaticamente.
            Enquanto isso, as conversas podem estar desatualizadas.
        </AppNotice>
        <main
            class="chat-shell"
            :class="{
                'profile-collapsed': profileCollapsed,
            }"
        >
            <section
                class="list-pane"
                :class="{ 'mobile-hidden': mobilePane !== 'list' }"
            >
                <div class="conversations-heading">
                    <h1 class="conversations-title">Conversas</h1>
                    <p>Atendimentos e conversas com seus clientes.</p>
                </div>
                <div
                    class="assignment-segments"
                    role="group"
                    aria-label="Atribuição das conversas"
                >
                    <button
                        v-for="option in assignmentOptions"
                        :key="option.value"
                        type="button"
                        :aria-pressed="assignment === option.value"
                        @click="assignment = option.value"
                    >
                        {{ option.title }}
                        <span v-if="assignmentCounts">{{
                            assignmentCounts[option.value]
                        }}</span>
                    </button>
                </div>
                <div class="search-row">
                    <label class="search"
                        ><Search :size="16" aria-hidden="true" /><Input
                            v-model="search"
                            :type="privacyEnabled ? 'password' : 'text'"
                            class="h-full rounded-none border-0 bg-transparent px-0 shadow-none focus-visible:border-0 focus-visible:ring-0 dark:bg-transparent"
                            aria-label="Buscar por nome ou telefone"
                            placeholder="Buscar conversas"
                    /></label>
                    <button
                        type="button"
                        class="filter-trigger"
                        :class="{ active: activeFilterCount > 0 }"
                        :aria-label="
                            activeFilterCount
                                ? `Filtrar conversas, ${activeFilterCount} critérios ativos`
                                : 'Filtrar conversas'
                        "
                        :aria-expanded="filterOpen"
                        aria-haspopup="dialog"
                        title="Filtrar conversas"
                        @click="openFilters"
                    >
                        <ListFilter :size="18" aria-hidden="true" />
                        <span v-if="activeFilterCount" class="filter-count">{{
                            activeFilterCount
                        }}</span>
                    </button>
                </div>
                <AppButton
                    v-if="nextCursor"
                    :disabled="loadingThreads"
                    @click="loadMoreChats"
                    >Carregar mais conversas</AppButton
                >
                <div class="thread-list" @scroll="onListScroll">
                    <button
                        v-for="thread in threads"
                        :key="thread.id"
                        type="button"
                        class="thread"
                        :class="{ chosen: selected?.id === thread.id }"
                        :aria-pressed="selected?.id === thread.id"
                        @click="choose(thread)"
                    >
                        <span v-avatar="thread" class="avatar"
                            >{{
                                initials(
                                    privateName(thread.contact.display_name),
                                )
                            }}<img
                                v-if="messageAvatar(thread)"
                                :src="messageAvatar(thread)!"
                                alt=""
                                @error="avatarError(thread)"
                            />
                            <span
                                class="thread-channel"
                                aria-label="WhatsApp"
                                role="img"
                            >
                                <Phone :size="10" aria-hidden="true" />
                            </span>
                        </span>
                        <span class="thread-main"
                            ><span class="thread-top"
                                ><b>{{
                                    privateName(
                                        thread.contact.display_name,
                                        '',
                                    ) ||
                                    privatePhone(thread.contact.phone, '') ||
                                    'Contato sem nome'
                                }}</b
                                ><span class="thread-time"
                                    ><small>{{
                                        messageDate(thread.last_message_at)
                                    }}</small
                                    ><span
                                        v-if="thread.unread_count > 0"
                                        class="unread-dot"
                                        :aria-label="`${thread.unread_count} mensagens não lidas`"
                                        >{{
                                            thread.unread_count > 99
                                                ? '99+'
                                                : thread.unread_count
                                        }}</span
                                    ></span
                                ></span
                            ><small
                                v-if="thread.last_message_type"
                                class="message-preview"
                                >{{ previewText(thread) }}</small
                            >
                            <span class="thread-bottom"
                                ><small>{{ '' }}</small
                                ><em
                                    v-if="statusBadge(thread)"
                                    :class="statusBadge(thread)?.className"
                                    >{{ statusBadge(thread)?.label }}</em
                                ></span
                            ></span
                        >
                    </button>
                    <AppNotice v-if="threadsError" variant="error">
                        Não foi possível carregar as conversas.
                        <button type="button" @click="loadThreads()">
                            Tentar novamente
                        </button>
                    </AppNotice>
                    <AppLoading
                        v-else-if="loadingThreads && !threadsReady"
                        label="Carregando conversas…"
                    />
                    <p
                        v-else-if="threadsReady && !threads.length"
                        class="empty"
                    >
                        {{
                            activeFilterCount || search
                                ? 'Nenhuma conversa encontrada.'
                                : 'As conversas aparecerão após a primeira mensagem recebida.'
                        }}
                    </p>
                </div>
            </section>
            <section
                class="chat-pane"
                :class="{ 'mobile-hidden': mobilePane !== 'chat' }"
            >
                <template v-if="selected">
                    <header class="chat-heading">
                        <button
                            class="back"
                            type="button"
                            aria-label="Voltar para conversas"
                            title="Voltar para conversas"
                            @click="mobilePane = 'list'"
                        >
                            <ArrowLeft :size="20" /></button
                        ><span class="avatar mini">
                            {{
                                initials(
                                    privateName(selected.contact.display_name),
                                )
                            }}<img
                                v-if="messageAvatar(selected)"
                                :src="messageAvatar(selected)!"
                                alt=""
                                @error="avatarError(selected)"
                            />
                        </span>
                        <div class="title">
                            <b>{{
                                privateName(
                                    selected.contact.display_name,
                                    '',
                                ) || privatePhone(selected.contact.phone, '')
                            }}</b
                            ><small
                                ><PrivatePhone :value="selected.contact.phone"
                            /></small>
                            <small class="service-state"
                                >{{ humanStatus }} ·
                                {{
                                    selected.assigned_to?.name ||
                                    'Sem responsável'
                                }}</small
                            >
                        </div>
                        <div class="actions">
                            <!--
                        <em
                            v-if="statusBadge(selected)"
                            :class="statusBadge(selected)?.className"
                            >{{ statusBadge(selected)?.label }}</em
                        >
                        -->
                            <button
                                class="profile-trigger"
                                type="button"
                                :aria-label="
                                    profileCollapsed
                                        ? 'Abrir perfil do contato'
                                        : 'Recolher perfil do contato'
                                "
                                :aria-expanded="
                                    !profileCollapsed ||
                                    mobilePane === 'profile'
                                "
                                title="Perfil do contato"
                                @click="toggleContactProfile"
                            >
                                <ContactRound :size="20" />
                            </button>
                        </div>
                    </header>
                    <p class="retention">
                        Histórico salvo nesta conversa. Mensagens anteriores
                        podem não estar disponíveis.
                    </p>
                    <div
                        ref="messagesElement"
                        class="messages"
                        @scroll.passive="updateLatestPosition"
                    >
                        <AppButton
                            v-if="historyNextCursor !== null"
                            type="button"
                            variant="secondary"
                            :disabled="loadingOlder || historyRefreshing"
                            @click="loadOlderMessages"
                            >{{
                                loadingOlder
                                    ? 'Carregando…'
                                    : 'Carregar mensagens anteriores'
                            }}</AppButton
                        >
                        <AppLoading
                            v-if="historyLoading"
                            label="Carregando mensagens…"
                        />
                        <AppNotice v-else-if="historyError" variant="error">
                            Não foi possível carregar as mensagens.
                            <button type="button" @click="loadHistory(false)">
                                Tentar novamente
                            </button>
                        </AppNotice>
                        <AppNotice
                            v-else-if="olderHistoryError"
                            variant="warning"
                        >
                            Não foi possível carregar as mensagens anteriores.
                            Tente novamente.
                        </AppNotice>
                        <p v-else-if="!messages.length" class="no-messages">
                            {{ emptyHistoryMessage }}
                        </p>
                        <AppNotice v-if="historyLimited" variant="warning"
                            >A sincronização recuperou um trecho limitado de
                            mensagens recentes. O histórico anterior pode estar
                            incompleto.</AppNotice
                        >
                        <AppNotice
                            v-if="historySyncStatus === 'failed'"
                            variant="warning"
                        >
                            Não foi possível atualizar as mensagens recentes. O
                            histórico salvo continua disponível.
                            <button type="button" @click="loadHistory(true)">
                                Tentar atualizar
                            </button>
                        </AppNotice>
                        <div
                            v-for="message in messages"
                            :key="message.id"
                            v-media="isImage(message) ? message : null"
                            :data-message-id="message.id"
                            class="message-row"
                            :class="message.from_me ? 'mine' : 'theirs'"
                        >
                            <article class="bubble">
                                <div
                                    v-if="isAudio(message)"
                                    class="audio-message"
                                >
                                    <span
                                        >{{
                                            message.is_voice
                                                ? 'Mensagem de voz'
                                                : 'Áudio'
                                        }}<template
                                            v-if="message.duration_seconds"
                                        >
                                            ·
                                            {{
                                                durationLabel(
                                                    message.duration_seconds,
                                                )
                                            }}</template
                                        ></span
                                    >
                                    <audio
                                        v-if="message.media_url"
                                        :src="message.media_url"
                                        controls
                                        preload="none"
                                        aria-label="Reproduzir áudio da conversa"
                                        @error="renewMedia(message)"
                                    />
                                    <p v-else-if="message.media_unavailable">
                                        Arquivo indisponível.
                                    </p>
                                    <AppButton
                                        v-else-if="message.media_endpoint"
                                        type="button"
                                        variant="secondary"
                                        :disabled="message.media_loading"
                                        @click="renewMedia(message, false)"
                                    >
                                        {{
                                            message.media_loading
                                                ? 'Carregando áudio…'
                                                : message.media_error
                                                  ? 'Tentar carregar áudio'
                                                  : 'Carregar áudio'
                                        }}
                                    </AppButton>
                                </div>
                                <button
                                    v-else-if="
                                        isImage(message) && message.media_url
                                    "
                                    class="image-preview"
                                    aria-haspopup="dialog"
                                    title="Ampliar imagem"
                                    @click="
                                        expandedImage = message.media_url || '';
                                        imageDialog?.showModal();
                                    "
                                >
                                    <img
                                        :src="message.media_url"
                                        alt="Imagem enviada na conversa"
                                        @error="renewMedia(message)"
                                    />
                                </button>
                                <div
                                    v-else-if="isImage(message)"
                                    class="image-placeholder"
                                >
                                    <span v-if="message.media_unavailable"
                                        >Arquivo indisponível.</span
                                    >
                                    <AppButton
                                        v-else-if="message.media_error"
                                        type="button"
                                        variant="secondary"
                                        @click="renewMedia(message, false)"
                                    >
                                        Tentar carregar imagem
                                    </AppButton>
                                    <span v-else>{{
                                        message.media_loading
                                            ? 'Carregando imagem…'
                                            : 'Imagem'
                                    }}</span>
                                </div>
                                <AppButton
                                    v-else-if="
                                        message.media_endpoint &&
                                        !message.media_url &&
                                        ![
                                            'text',
                                            'conversation',
                                            'extendedtextmessage',
                                            'extended_text_message',
                                            'menu',
                                        ].includes(message.type) &&
                                        !message.media_unavailable
                                    "
                                    type="button"
                                    variant="secondary"
                                    :disabled="message.media_loading"
                                    @click="renewMedia(message, false)"
                                    >{{
                                        message.media_loading
                                            ? 'Carregando…'
                                            : message.media_error
                                              ? 'Tentar carregar anexo'
                                              : 'Carregar anexo'
                                    }}</AppButton
                                >
                                <p v-else-if="message.media_unavailable">
                                    Arquivo indisponível.
                                </p>
                                <a
                                    v-else-if="message.media_url"
                                    :href="message.media_url"
                                    target="_blank"
                                    rel="noopener"
                                    >Ver anexo</a
                                >
                                <p v-if="message.caption || message.text">
                                    {{ message.caption || message.text }}
                                </p>
                                <p v-if="message.media_error" role="status">
                                    Falha temporária. Aguarde alguns segundos e
                                    tente novamente.
                                </p>
                                <small
                                    >{{ messageDate(message.timestamp)
                                    }}<span
                                        v-if="
                                            message.sending_status === 'sending'
                                        "
                                    >
                                        · Enviando</span
                                    ><span
                                        v-else-if="
                                            message.sending_status ===
                                            'confirmation_pending'
                                        "
                                    >
                                        · Aguardando confirmação</span
                                    ><span
                                        v-else-if="
                                            message.sending_status === 'failed'
                                        "
                                        class="delivery-error"
                                    >
                                        · Falhou</span
                                    ></small
                                >
                            </article>
                        </div>
                        <button
                            v-if="hasNewMessages"
                            class="new-messages-button"
                            type="button"
                            @click="retryReadFromLatestButton"
                        >
                            <ArrowDown :size="16" /> Novas mensagens
                        </button>
                    </div>
                    <div class="composer-area">
                        <p v-if="!canCompose" class="composer-hint">
                            {{
                                page.props.canActOnChat
                                    ? 'Altere a atribuição no perfil para responder.'
                                    : 'Seu acesso permite consultar esta conversa.'
                            }}
                        </p>
                        <p
                            v-else-if="
                                selected.status !== 'in_progress' ||
                                !selected.assigned_to
                            "
                            class="composer-hint"
                        >
                            Ao enviar, você assume o atendimento e pausa a
                            automação.
                        </p>
                        <div
                            v-if="voiceActive"
                            class="voice-composer"
                            aria-live="polite"
                        >
                            <span v-if="voiceState === 'requesting'"
                                >Aguardando permissão do microfone…</span
                            >
                            <template
                                v-else-if="
                                    voiceState === 'recording' ||
                                    voiceState === 'stopping'
                                "
                            >
                                <span class="recording-indicator"
                                    >● Gravando
                                    {{ durationLabel(voiceSeconds) }} /
                                    2:00</span
                                >
                                <AppButton
                                    type="button"
                                    variant="secondary"
                                    :disabled="voiceState === 'stopping'"
                                    @click="stopVoice"
                                >
                                    Parar
                                </AppButton>
                            </template>
                            <template v-else-if="voiceState === 'preview'">
                                <span
                                    >Prévia ·
                                    {{ durationLabel(voiceSeconds) }}</span
                                >
                                <audio
                                    :src="voicePreviewUrl"
                                    controls
                                    preload="metadata"
                                    aria-label="Ouvir gravação antes de enviar"
                                />
                                <AppButton
                                    type="button"
                                    :disabled="!canRecord"
                                    @click="sendVoice"
                                    variant="primary"
                                >
                                    Enviar áudio
                                </AppButton>
                            </template>
                            <AppButton
                                type="button"
                                variant="secondary"
                                @click="discardVoice"
                            >
                                Descartar
                            </AppButton>
                        </div>
                        <AppNotice v-if="voiceError" variant="error">
                            {{ voiceError }}
                        </AppNotice>
                        <form class="composer" @submit="sendMessage">
                            <label class="attach" title="Anexar arquivo"
                                ><Plus :size="20" /><input
                                    type="file"
                                    aria-label="Anexar arquivo"
                                    :disabled="composerBlocked"
                                    accept="image/*,video/mp4,video/quicktime,.pdf,.doc,.docx"
                                    @change="sendFile"
                            /></label>
                            <Dialog
                                v-if="canCompose"
                                v-model:open="flowPickerOpen"
                            >
                                <DialogTrigger as-child>
                                    <button
                                        type="button"
                                        class="flow-button"
                                        :disabled="
                                            composerBlocked || startingFlow
                                        "
                                        aria-label="Executar fluxo"
                                        title="Executar fluxo"
                                    >
                                        <Workflow
                                            :size="18"
                                            aria-hidden="true"
                                        />
                                    </button>
                                </DialogTrigger>
                                <DialogContent
                                    class="max-h-[calc(100dvh-2rem)] overflow-y-auto sm:max-w-sm"
                                >
                                    <DialogHeader class="pr-10 text-left">
                                        <DialogTitle
                                            >Executar fluxo</DialogTitle
                                        >
                                        <DialogDescription>
                                            Escolha o fluxo para este contato. A
                                            seleção inicia a execução.
                                        </DialogDescription>
                                    </DialogHeader>
                                    <AppLoading
                                        v-if="startingFlow"
                                        label="Iniciando fluxo…"
                                    />
                                    <p
                                        v-if="flowBlockReason"
                                        class="text-sm text-muted-foreground"
                                        role="status"
                                    >
                                        {{ flowBlockReason }}
                                    </p>
                                    <template v-else>
                                        <p
                                            v-if="flowError"
                                            class="text-sm text-destructive"
                                            role="alert"
                                        >
                                            {{ flowError }}
                                        </p>
                                        <AppLoading
                                            v-if="loadingFlows"
                                            label="Carregando fluxos…"
                                        />
                                        <ul
                                            v-else-if="flowOptions.length"
                                            class="grid gap-2"
                                        >
                                            <li
                                                v-for="flow in flowOptions"
                                                :key="flow.id"
                                            >
                                                <AppButton
                                                    variant="secondary"
                                                    class="h-auto min-h-11 w-full justify-start text-left wrap-anywhere whitespace-normal"
                                                    :disabled="
                                                        composerBlocked ||
                                                        startingFlow
                                                    "
                                                    @click="
                                                        startConversationFlow(
                                                            flow.id,
                                                        )
                                                    "
                                                >
                                                    {{ flow.name }}
                                                </AppButton>
                                            </li>
                                        </ul>
                                        <p
                                            v-else-if="!flowError"
                                            class="text-sm text-muted-foreground"
                                        >
                                            Nenhum fluxo ativo e publicado.
                                        </p>
                                    </template>
                                </DialogContent>
                            </Dialog>
                            <Textarea
                                v-model="draft"
                                rows="1"
                                :disabled="composerBlocked"
                                aria-label="Mensagem para o contato"
                                placeholder="Mensagem…"
                                @keydown.enter.exact.prevent="sendMessage"
                            />
                            <button
                                type="button"
                                class="voice-button"
                                :disabled="composerBlocked"
                                aria-label="Gravar mensagem de voz"
                                title="Gravar mensagem de voz"
                                @click="startVoice"
                            >
                                <Mic :size="18" />
                            </button>
                            <button
                                class="send"
                                :disabled="composerBlocked || !draft.trim()"
                                aria-label="Enviar mensagem"
                                title="Enviar mensagem"
                            >
                                <Send :size="18" />
                            </button>
                        </form>
                    </div>
                </template>
                <div v-else class="empty-chat">
                    <h2>Selecione uma conversa</h2>
                    <p>
                        Escolha um contato na lista para começar o atendimento.
                    </p>
                </div>
            </section>
            <aside
                v-if="selected"
                class="profile-pane"
                :class="{ 'profile-mobile-open': mobilePane === 'profile' }"
            >
                <header class="profile-heading">
                    <button
                        class="back"
                        aria-label="Voltar para conversa"
                        title="Voltar para conversa"
                        @click="mobilePane = 'chat'"
                    >
                        <ArrowLeft :size="20" /></button
                    ><b>Perfil do contato</b
                    ><button
                        class="profile-collapse"
                        title="Recolher perfil do contato"
                        aria-label="Recolher perfil do contato"
                        @click="profileCollapsed = true"
                    >
                        <PanelRightClose :size="18" />
                    </button>
                </header>
                <div class="identity">
                    <span class="avatar big"
                        >{{
                            initials(
                                privateName(selected.contact.display_name),
                            )
                        }}<img
                            v-if="messageAvatar(selected)"
                            :src="messageAvatar(selected)!"
                            alt=""
                            @error="avatarError(selected)" /></span
                    ><b>{{
                        privateName(selected.contact.display_name, '') ||
                        'Contato sem nome'
                    }}</b
                    ><small
                        ><PrivatePhone :value="selected.contact.phone"
                    /></small>
                </div>
                <section
                    class="service-controls"
                    aria-labelledby="service-heading"
                >
                    <h3 id="service-heading">Atendimento</h3>
                    <p><strong>Estado:</strong> {{ humanStatus }}</p>
                    <p>
                        <strong>Responsável:</strong>
                        {{ selected.assigned_to?.name || 'Sem responsável' }}
                    </p>
                    <AppButton
                        v-if="
                            page.props.canActOnChat &&
                            !selected.assigned_to &&
                            (selected.status === 'bot' ||
                                selected.status === 'completed')
                        "
                        variant="secondary"
                        class="full"
                        :disabled="busy"
                        @click="action('open')"
                        >Abrir atendimento</AppButton
                    >
                    <AppButton
                        v-if="
                            page.props.canActOnChat &&
                            (selected.assigned_to?.id !== me.id ||
                                selected.status !== 'in_progress')
                        "
                        variant="primary"
                        class="full"
                        :disabled="busy"
                        @click="action('claim')"
                        >Assumir para mim</AppButton
                    >
                    <div
                        v-if="isAdmin && page.props.assignableMembers?.length"
                        class="assignment-picker"
                    >
                        <AppSelect
                            v-model="assignUserId"
                            aria-label="Atribuir a membro da equipe"
                        >
                            <option value="">Escolher membro da equipe</option>
                            <option
                                v-for="member in page.props.assignableMembers"
                                :key="member.id"
                                :value="String(member.id)"
                            >
                                {{ member.name }}
                            </option>
                        </AppSelect>
                        <AppButton
                            variant="secondary"
                            :disabled="busy || !assignUserId"
                            @click="assignContact"
                            >Atribuir</AppButton
                        >
                    </div>
                    <AppButton
                        v-if="
                            ['open', 'in_progress'].includes(selected.status) &&
                            (selected.assigned_to?.id === me.id || isAdmin)
                        "
                        variant="secondary"
                        class="full"
                        :disabled="busy"
                        @click="action('finish')"
                        >Finalizar atendimento</AppButton
                    >
                </section>
                <form class="profile-form" @submit.prevent="saveContact">
                    <label
                        >Nome<Input
                            :model-value="
                                privateName(contactForm.display_name, '')
                            "
                            :readonly="privacyEnabled"
                            @update:model-value="
                                contactForm.display_name = String($event)
                            " /></label
                    ><label
                        >E-mail<Input
                            v-model="contactForm.email"
                            type="email" /></label
                    ><label
                        >CPF<Input
                            v-model="contactForm.cpf"
                            inputmode="numeric" /></label
                    ><AppButton
                        type="submit"
                        variant="secondary"
                        class="full"
                        :disabled="busy"
                        >Salvar perfil</AppButton
                    >
                </form>
                <section
                    v-if="
                        selected.contact.tags?.length ||
                        selected.contact.custom_fields?.length
                    "
                    class="profile-data"
                >
                    <h3>Dados do contato</h3>
                    <p v-if="selected.contact.tags?.length">
                        <b>Etiquetas:</b>
                        {{
                            selected.contact.tags
                                .map((tag) => tag.name)
                                .join(', ')
                        }}
                    </p>
                    <p
                        v-for="field in selected.contact.custom_fields"
                        :key="field.id"
                    >
                        <b>{{ field.name }}:</b> {{ field.value || '—' }}
                    </p>
                </section>
                <section
                    ref="automationRegion"
                    class="automation-pause"
                    aria-labelledby="automation-heading"
                >
                    <div class="automation-heading">
                        <h3 id="automation-heading">Automação</h3>
                        <span
                            data-automation-status
                            tabindex="-1"
                            class="automation-status"
                            :class="`automation-status-${selected.automation?.state || 'allowed'}`"
                            role="status"
                            aria-live="polite"
                        >
                            <CirclePause
                                v-if="selected.automation?.state === 'paused'"
                                :size="14"
                                aria-hidden="true"
                            />
                            <CircleOff
                                v-else-if="
                                    selected.automation?.state === 'unavailable'
                                "
                                :size="14"
                                aria-hidden="true"
                            />
                            <CircleCheck v-else :size="14" aria-hidden="true" />
                            {{ automationStatus }}
                        </span>
                    </div>
                    <div class="automation-summary" aria-live="polite">
                        <p v-if="selected.automation?.state === 'unavailable'">
                            Indisponível sem uma conexão do WhatsApp.
                        </p>
                        <template v-else>
                            <template v-if="automationPauseLabel">
                                <p class="automation-deadline">
                                    {{ automationPauseLabel }}
                                </p>
                                <p
                                    v-if="selected.automation?.expires_at"
                                    class="automation-helper"
                                >
                                    Fuso: {{ automationTimezone }}
                                </p>
                                <p>
                                    Ao liberar, a automação aguarda um novo
                                    gatilho.
                                </p>
                            </template>
                            <p
                                v-if="
                                    selected.automation?.pause_reasons.includes(
                                        'human',
                                    )
                                "
                                class="automation-human"
                            >
                                Finalize o atendimento humano para liberar a
                                automação.
                            </p>
                            <p
                                v-if="
                                    selected.automation?.execution_status ===
                                    'running'
                                "
                            >
                                Execução em andamento.
                            </p>
                            <p
                                v-else-if="
                                    selected.automation?.execution_status ===
                                    'waiting_reply'
                                "
                            >
                                Aguardando resposta do contato.
                            </p>
                            <p
                                v-else-if="
                                    selected.automation?.execution_status ===
                                    'waiting_menu'
                                "
                            >
                                Aguardando escolha no menu.
                            </p>
                            <p
                                v-else-if="
                                    selected.automation?.execution_status ===
                                    'waiting_ai'
                                "
                            >
                                Atendimento com IA em andamento.
                            </p>
                            <p class="automation-helper">
                                Apenas este contato nesta conexão do WhatsApp.
                            </p>
                        </template>
                    </div>
                    <template
                        v-if="selected.automation?.state !== 'unavailable'"
                    >
                        <AppButton
                            v-if="
                                page.props.canActOnChat &&
                                selected.automation?.can_pause &&
                                !pauseFormOpen
                            "
                            data-pause-trigger
                            data-automation-action
                            type="button"
                            variant="secondary"
                            class="full"
                            :disabled="automationBusy"
                            @click="openPauseForm"
                            >Pausar automação</AppButton
                        >
                        <form
                            v-if="
                                page.props.canActOnChat &&
                                pauseFormOpen &&
                                selected.automation?.can_pause
                            "
                            class="automation-form"
                            @submit.prevent="changeAutomation('pause')"
                        >
                            <fieldset :disabled="automationBusy">
                                <legend>Por quanto tempo?</legend>
                                <div
                                    v-for="choice in pauseChoices"
                                    :key="choice.value"
                                    class="automation-choice"
                                >
                                    <label
                                        class="automation-option"
                                        :class="{
                                            'automation-option-selected':
                                                pauseForm.choice ===
                                                choice.value,
                                        }"
                                    >
                                        <input
                                            v-model="pauseForm.choice"
                                            type="radio"
                                            :value="choice.value"
                                            :aria-label="choice.label"
                                            name="automation-pause-mode"
                                            :aria-describedby="`pause-description-${choice.value}`"
                                        />
                                        <span
                                            ><strong>{{ choice.label }}</strong
                                            ><span
                                                :id="`pause-description-${choice.value}`"
                                                class="automation-helper"
                                                >{{ choice.description }}</span
                                            ></span
                                        >
                                    </label>
                                    <div
                                        v-if="
                                            choice.value === 'custom' &&
                                            pauseForm.choice === 'custom'
                                        "
                                        class="automation-custom"
                                    >
                                        <div class="automation-date-fields">
                                            <label
                                                >Data<Input
                                                    v-model="pauseForm.date"
                                                    type="date"
                                                    required
                                                    aria-describedby="automation-timezone automation-error"
                                            /></label>
                                            <label
                                                >Horário<Input
                                                    v-model="pauseForm.time"
                                                    type="time"
                                                    required
                                                    aria-describedby="automation-timezone automation-error"
                                            /></label>
                                        </div>
                                        <p
                                            id="automation-timezone"
                                            class="automation-helper"
                                        >
                                            Fuso: {{ automationTimezone }}
                                        </p>
                                    </div>
                                </div>
                                <p class="automation-impact">
                                    A execução atual será interrompida. Quando a
                                    pausa terminar, a automação poderá iniciar
                                    com um novo gatilho.
                                </p>
                                <div class="automation-actions">
                                    <AppButton
                                        type="button"
                                        variant="secondary"
                                        @click="cancelPauseForm"
                                        >Cancelar</AppButton
                                    >
                                    <AppButton
                                        type="submit"
                                        variant="primary"
                                        :loading="automationBusy"
                                        >{{
                                            automationBusy
                                                ? 'Pausando…'
                                                : 'Confirmar pausa'
                                        }}</AppButton
                                    >
                                </div>
                            </fieldset>
                        </form>
                        <AppButton
                            v-if="
                                page.props.canActOnChat &&
                                selected.automation?.can_resume
                            "
                            data-automation-action
                            type="button"
                            variant="secondary"
                            class="full"
                            :loading="automationBusy"
                            @click="changeAutomation('resume')"
                            >{{
                                automationBusy
                                    ? 'Retomando…'
                                    : 'Retomar automação'
                            }}</AppButton
                        >
                        <p
                            id="automation-error"
                            class="automation-error"
                            role="alert"
                            tabindex="-1"
                            :hidden="!automationError"
                        >
                            {{ automationError }}
                        </p>
                    </template>
                </section>
                <section class="note-area">
                    <ContactSequence
                        v-if="workspace && selected"
                        :key="`${workspace.id}:${selected.contact.id}`"
                        :workspace-id="workspace.id"
                        :contact-id="selected.contact.id"
                    />
                    <h3>Notas internas</h3>
                    <p id="note-help" class="form-help">
                        Visíveis apenas para a equipe.
                    </p>
                    <div
                        v-for="note in selected.notes || []"
                        :key="note.id"
                        class="note"
                    >
                        <p>{{ note.body }}</p>
                        <small
                            >{{ note.author }} ·
                            {{ time(note.created_at) }}</small
                        >
                    </div>
                    <Textarea
                        v-model="noteDraft"
                        rows="3"
                        aria-label="Adicionar nota interna"
                        aria-describedby="note-help"
                        placeholder="Adicionar nota interna"
                    /><AppButton
                        variant="secondary"
                        class="full"
                        :disabled="!noteDraft.trim()"
                        @click="addNote"
                    >
                        Adicionar nota
                    </AppButton>
                </section>
            </aside>
            <aside v-else class="profile-pane empty-profile">
                O perfil do contato aparece aqui.
            </aside>
            <dialog
                ref="imageDialog"
                class="image-modal"
                aria-label="Imagem ampliada"
                @click.self="imageDialog?.close()"
                @close="expandedImage = ''"
            >
                <button
                    class="image-modal-close"
                    aria-label="Fechar imagem"
                    title="Fechar imagem"
                    autofocus
                    @click="imageDialog?.close()"
                >
                    <X :size="20" /></button
                ><img
                    v-if="expandedImage"
                    :src="expandedImage"
                    alt="Imagem ampliada"
                />
            </dialog>
        </main>
    </div>
    <Dialog :open="filterOpen" @update:open="filterOpen = $event">
        <DialogContent
            class="conversation-filter-dialog max-h-[calc(100dvh-2rem)] w-[min(380px,calc(100vw-2rem))] overflow-y-auto p-5"
        >
            <DialogHeader class="text-left">
                <DialogTitle>Filtrar conversas</DialogTitle>
                <DialogDescription>
                    Combine atribuição, atendimento, janela de 24h e etiquetas.
                </DialogDescription>
            </DialogHeader>
            <div class="conversation-filter-fields">
                <label class="filter-field">
                    <span>Atribuição</span>
                    <AppSelect
                        v-model="draftAssignment"
                        aria-label="Atribuição"
                    >
                        <option value="all">Todos</option>
                        <option value="mine">Meus chats</option>
                        <option value="unassigned">Não atribuídos</option>
                    </AppSelect>
                </label>
                <label class="filter-field">
                    <span>Janela de 24h</span>
                    <AppSelect
                        v-model="draftWindow24h"
                        aria-label="Janela de 24h"
                    >
                        <option value="all">Todos</option>
                        <option value="active">Dentro da janela de 24h</option>
                        <option value="inactive">Fora da janela de 24h</option>
                    </AppSelect>
                </label>
                <label class="filter-checkbox">
                    <input v-model="draftOpenOnly" type="checkbox" />
                    <span>Atendimentos abertos</span>
                </label>
                <fieldset class="filter-tag-fieldset">
                    <legend>Etiquetas</legend>
                    <p v-if="!workspaceTags.length" class="filter-empty">
                        Nenhuma etiqueta cadastrada.
                    </p>
                    <template v-else>
                        <p class="form-help">
                            A conversa aparece se o contato tiver pelo menos uma
                            das etiquetas selecionadas.
                        </p>
                        <div
                            v-if="selectedFilterTags.length"
                            class="filter-tag-chips"
                            aria-label="Etiquetas selecionadas"
                        >
                            <span
                                v-for="tag in selectedFilterTags"
                                :key="tag.id"
                                class="filter-tag-chip"
                            >
                                <span
                                    class="filter-tag-dot"
                                    :style="{ backgroundColor: tag.color }"
                                    aria-hidden="true"
                                />
                                <span>{{ tag.name }}</span>
                                <button
                                    type="button"
                                    :aria-label="`Remover etiqueta ${tag.name}`"
                                    @click="
                                        draftTagIds = draftTagIds.filter(
                                            (id) => id !== tag.id,
                                        )
                                    "
                                >
                                    <X :size="14" aria-hidden="true" />
                                </button>
                            </span>
                        </div>
                        <div class="filter-tag-search">
                            <Search :size="16" aria-hidden="true" />
                            <Input
                                v-model="tagSearch"
                                type="search"
                                placeholder="Buscar etiquetas"
                                aria-label="Buscar etiquetas"
                            />
                        </div>
                        <div class="filter-tag-list">
                            <label
                                v-for="tag in filteredTags"
                                :key="tag.id"
                                class="filter-checkbox"
                            >
                                <input
                                    v-model="draftTagIds"
                                    type="checkbox"
                                    :value="tag.id"
                                />
                                <span
                                    class="filter-tag-dot"
                                    :style="{ backgroundColor: tag.color }"
                                    aria-hidden="true"
                                ></span>
                                <span>{{ tag.name }}</span>
                            </label>
                            <p
                                v-if="!filteredTags.length"
                                class="filter-empty"
                                role="status"
                            >
                                Nenhuma etiqueta encontrada.
                            </p>
                        </div>
                    </template>
                </fieldset>
            </div>
            <DialogFooter>
                <AppButton variant="secondary" @click="clearFilters">
                    Limpar filtros
                </AppButton>
                <AppButton @click="applyFilters">Aplicar filtros</AppButton>
            </DialogFooter>
        </DialogContent>
    </Dialog>
    <AppDialog :dialog="dialog" @resolve="finish" />
</template>

<style scoped>
* {
    box-sizing: border-box;
}
.connection-setup {
    display: grid;
    place-items: center;
    min-height: 100%;
    padding: 32px 20px;
    color: var(--foreground);
}
.connection-setup-content {
    width: 100%;
    max-width: 480px;
    text-align: center;
}
.connection-setup-icon {
    display: grid;
    place-items: center;
    width: 64px;
    height: 64px;
    margin: 0 auto 24px;
    border-radius: 20px;
    background: var(--muted);
    color: var(--link);
}
.connection-setup h1 {
    margin: 0 0 12px;
    font-size: clamp(22px, 3vw, 28px);
    font-weight: 600;
    line-height: 1.25;
    letter-spacing: -0.025em;
}
.connection-setup p {
    color: var(--muted-foreground);
    font-size: 15px;
    line-height: 1.65;
}
.connection-setup-guidance {
    margin-top: 16px;
}
.connection-setup-actions {
    display: flex;
    flex-wrap: wrap;
    justify-content: center;
    gap: 12px;
    margin-top: 24px;
}
.realtime-notice {
    flex: none;
    padding: 10px 20px;
    background: var(--muted);
    color: var(--muted-foreground);
    font-size: 13px;
    line-height: 1.5;
}
.connected-chat {
    display: flex;
    flex-direction: column;
    height: 100%;
    min-height: 0;
}
.connected-chat > .chat-shell {
    flex: 1;
    height: auto;
}
.chat-shell {
    height: 100%;
    min-height: 0;
    min-width: 0;
    display: grid;
    grid-template-columns: 280px minmax(360px, 1fr) 290px;
    background: var(--background);
    color: var(--foreground);
    font-family: var(--font-sans);
    position: relative;
}
.chat-shell.profile-collapsed {
    grid-template-columns: 280px minmax(0, 1fr) 0;
}
.profile-collapsed .profile-pane {
    display: none;
}
.profile-collapse {
    display: grid;
    place-items: center;
    width: 30px;
    height: 30px;
    border: 1px solid var(--border);
    border-radius: 7px;
    background: var(--card);
    color: var(--muted-foreground);
    cursor: pointer;
}
.profile-collapse {
    margin-left: auto;
}
.profile-trigger {
    display: grid;
    place-items: center;
    flex: 0 0 auto;
    width: var(--control-height);
    height: var(--control-height);
    border: 1px solid var(--border);
    border-radius: 8px;
    background: var(--card);
    color: var(--foreground);
    cursor: pointer;
}
.profile-trigger:hover {
    background: var(--secondary);
}
.service-state {
    color: var(--muted-foreground);
}
.composer-hint {
    margin: 8px 12px 0;
    color: var(--muted-foreground);
    font-size: 12px;
}
.service-controls {
    display: grid;
    gap: 9px;
    padding: 14px 0;
    margin-bottom: 18px;
    border-top: 1px solid var(--border);
    border-bottom: 1px solid var(--border);
}
.service-controls h3,
.service-controls p {
    margin: 0;
}
.service-controls h3 {
    font-size: 13px;
}
.service-controls p {
    font-size: 12px;
    color: var(--muted-foreground);
}
.service-controls strong {
    color: var(--foreground);
}
.assignment-picker {
    display: grid;
    gap: 8px;
}
.mobile-workspace-select {
    display: none;
}
.mobile-workspace-label {
    display: none;
}
.user-dot,
.avatar {
    flex: 0 0 auto;
    display: grid;
    place-items: center;
    width: 40px;
    height: 40px;
    border-radius: 50%;
    background: var(--success-soft);
    color: var(--success);
    font-weight: 700;
    font-size: 12px;
}
.list-pane,
.profile-pane {
    background: var(--card);
    min-width: 0;
    overflow: auto;
    border-right: 1px solid var(--border);
}
.search-row {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 12px;
    border-bottom: 1px solid var(--border);
}
.search {
    flex: 1;
    min-width: 0;
    height: var(--control-height);
    padding: 0 10px;
    display: flex;
    align-items: center;
    gap: 8px;
    border: 1px solid var(--border);
    border-radius: 8px;
    color: var(--muted-foreground);
}
.search:focus-within {
    border-color: var(--ring);
    outline: 2px solid var(--ring);
    outline-offset: 1px;
}
.search input {
    border: 0;
    outline: 0;
    min-width: 0;
    min-height: 0;
    width: 100%;
    font: inherit;
    font-size: 11px;
}
.filter-trigger {
    position: relative;
    flex: 0 0 var(--control-height);
    display: grid;
    place-items: center;
    width: var(--control-height);
    height: var(--control-height);
    border: 1px solid var(--border);
    border-radius: 8px;
    background: var(--card);
    color: var(--foreground);
}
.filter-trigger:hover,
.filter-trigger.active {
    background: var(--accent);
    color: var(--accent-foreground);
}
.filter-count {
    position: absolute;
    top: -6px;
    right: -5px;
    display: grid;
    place-items: center;
    min-width: 18px;
    height: 18px;
    padding: 0 3px;
    border-radius: 9px;
    background: var(--primary);
    color: var(--primary-foreground);
    font-size: 10px;
    font-weight: 700;
}
.conversation-filter-fields {
    display: grid;
    gap: 18px;
    min-width: 0;
}
.filter-field {
    display: grid;
    gap: 7px;
    font-size: 13px;
    font-weight: 600;
}
.filter-checkbox {
    display: flex;
    align-items: center;
    gap: 10px;
    min-height: 40px;
    font-size: 14px;
    cursor: pointer;
}
.filter-checkbox input {
    flex: none;
    width: 18px;
    height: 18px;
    accent-color: var(--primary);
}
.filter-tag-fieldset {
    min-width: 0;
    margin: 0;
    padding: 0;
    border: 0;
}
.filter-tag-fieldset legend {
    margin-bottom: 6px;
    font-size: 13px;
    font-weight: 600;
}
.filter-tag-list {
    max-height: min(34vh, 220px);
    overflow-y: auto;
}
.filter-tag-search {
    position: relative;
    margin-bottom: 8px;
}
.filter-tag-search > svg {
    position: absolute;
    left: 12px;
    top: 50%;
    transform: translateY(-50%);
    color: var(--muted-foreground);
    pointer-events: none;
}
.filter-tag-search > input {
    padding-left: 36px;
}
.filter-tag-chips {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    margin-bottom: 10px;
}
.filter-tag-chip {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    max-width: 100%;
    padding: 3px 3px 3px 10px;
    border: 1px solid var(--border);
    border-radius: 999px;
    background: var(--secondary);
    color: var(--secondary-foreground);
    font-size: 13px;
}
.filter-tag-chip > span:nth-child(2) {
    min-width: 0;
    overflow-wrap: anywhere;
}
.filter-tag-chip button {
    display: grid;
    place-items: center;
    flex: none;
    width: 28px;
    height: 28px;
    border-radius: 50%;
    cursor: pointer;
}
.filter-tag-chip button:hover {
    background: var(--accent);
}
.filter-tag-chip button:focus-visible {
    outline: 2px solid var(--ring);
    outline-offset: 2px;
}
.filter-tag-dot {
    flex: none;
    width: 9px;
    height: 9px;
    border-radius: 50%;
}
.filter-empty {
    margin: 8px 0 0;
    color: var(--muted-foreground);
    font-size: 12px;
}
.thread-list {
    overflow: auto;
}
.thread {
    width: 100%;
    padding: 12px;
    display: flex;
    align-items: center;
    gap: 10px;
    border: 0;
    border-bottom: 1px solid var(--border);
    background: var(--card);
    text-align: left;
    cursor: pointer;
}
.thread:hover,
.thread.chosen {
    background: var(--accent);
}
.thread-main {
    flex: 1;
    min-width: 0;
    display: grid;
    gap: 8px;
}
.thread-top,
.thread-bottom {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 6px;
}
.thread-time {
    flex: 0 0 auto;
    display: flex;
    flex-direction: column;
    align-items: flex-end;
    gap: 4px;
}
.unread-dot {
    font-size: 0;
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: var(--primary);
    box-shadow: 0 0 0 1px var(--card);
}
.thread-top b {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    font-size: 11px;
}
.thread-top small,
.thread-bottom small {
    font-size: 9px;
    color: var(--muted-foreground);
}
.thread-bottom small {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.thread-bottom em,
.actions em {
    font-style: normal;
    white-space: nowrap;
    font-size: 9px;
    padding: 4px 6px;
    border-radius: 10px;
    background: var(--secondary);
    color: var(--muted-foreground);
}
.thread-bottom em.humanized,
.actions em.humanized {
    background: var(--warning-soft);
    color: var(--warning);
}
.thread-bottom em.bot-active,
.actions em.bot-active {
    background: var(--success-soft);
    color: var(--success);
}
.thread-bottom em.bot-paused,
.actions em.bot-paused {
    background: var(--secondary);
    color: var(--muted-foreground);
}
.empty {
    text-align: center;
    color: var(--muted-foreground);
    padding: 20px;
    font-size: 11px;
}
.chat-pane {
    min-width: 0;
    min-height: 0;
    overflow: hidden;
    display: flex;
    flex-direction: column;
    background: var(--background);
}
.chat-heading {
    flex: 0 0 68px;
    height: 68px;
    padding: 0 14px;
    display: flex;
    align-items: center;
    gap: 10px;
    background: var(--card);
    border-bottom: 1px solid var(--border);
}
.avatar.mini {
    height: 36px;
    width: 36px;
}
.title {
    display: grid;
    gap: 3px;
    min-width: 0;
}
.title b {
    font-size: 12px;
}
.title small {
    font-size: 10px;
    color: var(--muted-foreground);
}
.actions {
    margin-left: auto;
    display: flex;
    align-items: center;
    gap: 6px;
}

.compact {
    padding: 7px 9px;
}
.retention {
    margin: 0;
    padding: 8px;
    text-align: center;
    color: var(--muted-foreground);
    font-size: 9px;
}
.messages {
    flex: 1;
    min-height: 0;
    position: relative;
    overflow: auto;
    padding: 16px var(--page-gutter);
    display: flex;
    flex-direction: column;
    gap: 8px;
}
.new-messages-button {
    position: sticky;
    bottom: 8px;
    align-self: center;
    margin: 4px auto 0;
    padding: 8px 12px;
    border: 1px solid var(--border);
    border-radius: var(--radius);
    background: var(--card);
    color: var(--link);
    box-shadow: var(--shadow-popover);
    cursor: pointer;
}
.message-row {
    display: flex;
}
.message-row.mine {
    justify-content: flex-end;
}
.bubble {
    max-width: min(80%, 520px);
    background: var(--card);
    padding: 8px 12px;
    border: 1px solid var(--border);
    border-radius: var(--radius-card);
    font-size: 14px;
    line-height: 1.5;
    overflow-wrap: anywhere;
    white-space: pre-wrap;
}
.mine .bubble {
    background: var(--accent);
    color: var(--accent-foreground);
}
.bubble p {
    margin: 0;
}
.bubble small {
    display: block;
    text-align: right;
    color: var(--text-secondary);
    font-size: 12px;
    margin-top: 4px;
}
.delivery-error {
    color: var(--danger);
    font-weight: 600;
}
.history-warning,
.no-messages {
    margin: auto;
    padding: var(--card-padding);
    max-width: 360px;
    text-align: center;
    background: var(--card);
    border: 1px solid var(--border);
    border-radius: var(--radius-card);
    color: var(--muted-foreground);
    font-size: 12px;
    line-height: 1.6;
}
.waiting {
    padding: 10px;
    text-align: center;
    background: var(--warning-soft);
    color: var(--warning);
    font-size: 10px;
}
.waiting button {
    border: 0;
    background: none;
    color: var(--success);
    text-decoration: underline;
    cursor: pointer;
    font-weight: bold;
}
.composer {
    margin: 8px 12px 16px;
    padding: 8px;
    display: flex;
    align-items: end;
    gap: 8px;
    background: var(--card);
    border: 1px solid var(--border);
    border-radius: var(--radius-card);
}
.composer textarea {
    resize: none;
    flex: 1;
    min-width: 0;
    min-height: var(--control-height);
    max-height: 120px;
    overflow-y: auto;
    padding: 8px 12px;
    border: 1px solid var(--input);
    border-radius: var(--radius);
    background: var(--muted);
    box-shadow: none;
    outline: none;
    font: inherit;
    font-size: 14px;
    line-height: 22px;
}
.composer textarea:focus {
    border-color: var(--ring);
    outline: 2px solid var(--ring);
    outline-offset: 1px;
}
.attach,
.flow-button,
.voice-button,
.send {
    position: relative;
    flex: 0 0 var(--control-height);
    width: var(--control-height);
    height: var(--control-height);
    display: grid;
    place-items: center;
    border: 0;
    border-radius: 8px;
    background: var(--accent);
    color: var(--accent-foreground);
    font-size: 20px;
    cursor: pointer;
}
.attach:focus-within {
    outline: 2px solid var(--ring);
    outline-offset: 2px;
}
.attach input {
    position: absolute;
    inset: 0;
    width: 100%;
    opacity: 0;
    cursor: pointer;
}
.send {
    background: var(--primary);
    color: var(--primary-foreground);
    font-size: 13px;
}
.send:hover:not(:disabled),
.send:active:not(:disabled) {
    background: var(--primary-hover);
}
.locked {
    text-align: center;
    padding: 14px;
    background: var(--card);
    color: var(--muted-foreground);
    border-top: 1px solid var(--border);
    font-size: 10px;
}
.profile-pane {
    border-right: 0;
    border-left: 1px solid var(--border);
    padding: 0 15px 20px;
}
.profile-heading {
    height: 68px;
    display: flex;
    align-items: center;
    border-bottom: 1px solid var(--border);
    font-size: 12px;
}
.identity {
    padding: 19px 0;
    display: grid;
    justify-items: center;
    gap: 7px;
}
.avatar.big {
    width: 54px;
    height: 54px;
    font-size: 16px;
}
.identity b {
    font-size: 12px;
}
.identity small {
    font-size: 10px;
    color: var(--muted-foreground);
}
.profile-form,
.note-area {
    display: grid;
    gap: var(--form-field-gap);
}
.profile-form label,
.note-area {
    font-size: 10px;
    color: var(--muted-foreground);
}
.profile-form input,
.note-area textarea {
    width: 100%;
    padding: 8px;
    border: 1px solid var(--border);
    border-radius: 7px;
    font: inherit;
    font-size: 10px;
    resize: vertical;
}
.profile-form label {
    display: grid;
    gap: var(--form-label-gap);
}
.full {
    width: 100%;
}
.note-area {
    border-top: 1px solid var(--border);
    margin-top: 17px;
    padding-top: 14px;
}
.note-area h3 {
    margin: 0;
    color: var(--foreground);
    font-size: 14px;
    font-weight: 600;
}
.profile-data,
.automation-pause {
    margin-top: 15px;
    padding: 12px 0;
    border-top: 1px solid var(--border);
    color: var(--muted-foreground);
    font-size: 13px;
}
.profile-data h3 {
    margin: 0 0 8px;
    color: var(--foreground);
    font-size: 14px;
    font-weight: 600;
}
.profile-data p {
    margin: 5px 0;
    line-height: 1.5;
}
.automation-pause {
    font-size: 13px;
    display: grid;
    gap: 12px;
}
.automation-heading {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    flex-wrap: wrap;
}
.automation-pause h3 {
    margin: 0;
    color: var(--foreground);
    font-size: 14px;
}
.automation-status {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    border-radius: 999px;
    padding: 4px 8px;
    font-size: 12px;
    font-weight: 600;
}
.automation-status-allowed {
    background: var(--success-soft);
    color: var(--success);
}
.automation-status-paused {
    background: var(--warning-soft);
    color: var(--warning);
}
.automation-status-unavailable {
    background: var(--muted);
    color: var(--muted-foreground);
}
.automation-pause p {
    margin: 0;
    line-height: 1.5;
}
.automation-summary {
    display: grid;
    gap: 6px;
}
.automation-deadline {
    font-weight: 600;
    color: var(--foreground);
}
.automation-helper {
    display: block;
    font-size: 12px;
    font-weight: 400;
    color: var(--muted-foreground);
    line-height: 1.5;
}
.automation-human {
    border-left: 2px solid var(--warning);
    padding-left: 8px;
}
.automation-form fieldset {
    display: grid;
    gap: 8px;
    border: 0;
    margin: 0;
    padding: 0;
    min-width: 0;
}
.automation-form legend {
    margin-bottom: 10px;
    font-weight: 600;
    color: var(--foreground);
}
.automation-option {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    padding: 10px;
    min-height: 44px;
    border: 1px solid var(--border);
    border-radius: 8px;
    background: var(--background);
    color: var(--foreground);
    cursor: pointer;
}
.automation-option-selected {
    border-color: var(--primary);
    background: var(--accent);
}
.automation-option:focus-within {
    outline: 2px solid var(--ring);
    outline-offset: 2px;
}
.automation-option input {
    width: 16px;
    height: 16px;
    flex-shrink: 0;
    margin: 3px 0 0;
    accent-color: var(--primary);
}
.automation-option strong {
    font-size: 13px;
    font-weight: 600;
}
.automation-form fieldset:disabled .automation-option {
    opacity: 0.65;
    cursor: wait;
}
.automation-custom {
    margin-top: 10px;
    padding: 0 2px 4px;
}
.automation-date-fields {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    margin-bottom: 6px;
}
.automation-date-fields label {
    display: grid;
    gap: 6px;
    flex: 1 1 115px;
    min-width: 0;
    color: var(--foreground);
}
.automation-date-fields input {
    width: 100%;
    min-width: 0;
    min-height: 44px;
    box-sizing: border-box;
    padding: 8px;
    font: inherit;
}
.automation-pause .automation-impact {
    margin-top: 4px;
    padding: 10px;
    border-radius: 8px;
    background: var(--muted);
    font-size: 12px;
}
.automation-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-top: 4px;
}
.automation-actions button {
    flex: 1 1 auto;
    min-height: 44px;
}
.automation-pause > button {
    min-height: 44px;
}
.automation-pause .automation-error {
    color: var(--destructive);
}
@media (pointer: coarse) {
    .automation-date-fields input {
        font-size: 16px;
    }
}
.note {
    padding: 8px;
    border-radius: 7px;
    background: var(--background);
}
.note p {
    margin: 0 0 6px;
    font-size: 13px;
    overflow-wrap: anywhere;
    line-height: 1.45;
    color: var(--foreground);
}
.note small {
    font-size: 12px;
    color: var(--muted-foreground);
}
.empty-profile {
    display: grid;
    place-items: center;
    color: var(--muted-foreground);
    text-align: center;
    font-size: 11px;
}
.empty-chat {
    margin: auto;
    text-align: center;
    color: var(--muted-foreground);
}
.empty-chat h2 {
    font-size: 15px;
    color: var(--muted-foreground);
}
.empty-chat p {
    font-size: 11px;
}
.connect-box {
    margin: auto 14px;
    padding: 20px 15px;
    text-align: center;
    background: var(--background);
    border: 1px solid var(--border);
    border-radius: 13px;
}
.connect-symbol {
    margin: 0 auto 10px;
    width: 42px;
    height: 42px;
    display: grid;
    place-items: center;
    border-radius: 50%;
    background: var(--success-soft);
    color: var(--success);
    font-size: 22px;
}
.connect-box h2 {
    font-size: 14px;
    margin: 0 0 6px;
}
.connect-box p,
.connect-box small {
    font-size: 10px;
    line-height: 1.5;
    color: var(--muted-foreground);
}
.connect-box img {
    display: block;
    width: 180px;
    height: 180px;
    object-fit: contain;
    padding: 7px;
    margin: 10px auto;
    background: var(--card);
    border-radius: 8px;
}
.back {
    display: none;
}
.avatar {
    position: relative;
    overflow: hidden;
}
.avatar img {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    object-fit: cover;
    border-radius: inherit;
    background: var(--success-soft);
}
.profile-pane {
    height: 100%;
    min-height: 0;
    overflow-x: hidden;
    overflow-y: auto;
}
.profile-form,
.note-area {
    min-width: 0;
}
.profile-form input,
.note-area textarea {
    min-width: 0;
    max-width: 100%;
}
.settings-link {
    display: inline-block;
    text-decoration: none;
    margin-top: 10px;
}
.image-preview {
    display: block;
    padding: 0;
    border: 0;
    background: transparent;
    cursor: zoom-in;
    max-width: min(100%, 360px);
}
.image-placeholder {
    width: min(240px, 100%);
    min-height: 160px;
    display: grid;
    place-items: center;
}
.image-preview img {
    display: block;
    max-width: 100%;
    max-height: 360px;
    object-fit: contain;
    border-radius: 8px;
}
.image-modal[open] {
    display: grid;
    place-items: center;
    width: 100%;
    height: 100dvh;
    max-width: none;
    max-height: none;
    border: 0;
    padding: var(--page-gutter);
    background: transparent;
    cursor: zoom-out;
}
.image-modal::backdrop {
    background: var(--overlay);
}
.image-modal img {
    max-width: min(100%, 1200px);
    max-height: calc(100dvh - 2 * var(--page-gutter));
    object-fit: contain;
}
.image-modal-close {
    position: absolute;
    right: 18px;
    top: 12px;
    display: grid;
    place-items: center;
    width: 44px;
    height: 44px;
    border: 0;
    border-radius: 50%;
    background: rgb(0 0 0 / 70%);
    color: var(--primary-foreground);
    font-size: 28px;
    cursor: pointer;
}
.voice-composer {
    margin: 10px 13px 0;
    padding: 12px;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
    background: var(--card);
    border: 1px solid var(--border);
    border-radius: 11px;
    font-size: 12px;
}
.voice-composer audio,
.audio-message audio {
    display: block;
    width: min(100%, 280px);
    max-width: 100%;
}
.voice-composer audio {
    flex: 1 1 200px;
}
.audio-message {
    width: min(280px, 60vw);
    white-space: normal;
    display: grid;
    gap: 6px;
}
.audio-message span {
    font-size: 11px;
}
.recording-indicator,
.voice-error {
    color: var(--danger);
}
.voice-error {
    margin: 8px 13px;
    font-size: 12px;
}
.composer button:disabled,
.attach:has(input:disabled) {
    opacity: 0.5;
    cursor: default;
}
@media (max-width: 1023px) {
    .chat-shell {
        height: 100%;
        min-height: 0;
        display: block;
        position: relative;
    }
    .list-pane,
    .chat-pane {
        position: absolute;
        inset: 0;
        width: 100%;
        height: 100%;
        border: 0;
    }
    .mobile-workspace-select {
        display: block;
        max-width: min(60vw, 250px);
        padding: 3px 4px;
        border: 0;
        background: transparent;
        color: var(--muted-foreground);
        font-size: 10px;
        text-transform: uppercase;
    }
    .list-pane.mobile-hidden,
    .chat-pane.mobile-hidden {
        display: none;
    }
    .profile-pane {
        display: none;
    }
    .profile-pane.profile-mobile-open {
        position: absolute;
        z-index: 4;
        inset: 0;
        width: 100%;
        height: 100%;
        display: block;
        border: 0;
    }
    .search-row {
        padding-top: max(12px, env(safe-area-inset-top));
    }
    .chat-heading {
        flex-basis: auto;
        min-height: 62px;
        height: auto;
        padding: 0 9px;
    }
    .back {
        display: grid;
        place-items: center;
        width: 25px;
        border: 0;
        background: none;
        color: var(--brand-strong);
        font-size: 24px;
    }
    .actions em {
        display: none;
    }
    .actions .outline,
    .actions .title {
        max-width: 32vw;
    }
    .actions {
        margin-left: 0;
    }
    .messages {
        padding: 12px;
    }
    .bubble {
        max-width: 87%;
    }
    .composer {
        margin: 8px 8px max(8px, env(safe-area-inset-bottom));
    }
    .profile-heading {
        gap: 8px;
    }
    .profile-heading .back {
        display: grid;
    }
}
</style>

<style scoped>
.list-pane,
.chat-pane,
.profile-pane {
    min-width: 0;
    min-height: 0;
}
@container (max-width: 929px) {
    .chat-shell {
        grid-template-columns: 280px minmax(0, 1fr);
    }
    .chat-shell:not(.profile-collapsed) .profile-pane {
        position: absolute;
        top: 0;
        right: 0;
        z-index: 10;
        width: 290px;
        height: 100%;
        box-shadow: -16px 0 40px #0002;
    }
}
@media (max-width: 1023px) {
    .chat-shell,
    .chat-shell.profile-collapsed {
        display: block;
        height: 100%;
    }
    .chat-shell .profile-pane.profile-mobile-open {
        position: absolute;
        inset: 0;
        width: 100%;
        height: 100%;
        display: block;
        z-index: 10;
    }
    .chat-shell .profile-pane:not(.profile-mobile-open) {
        display: none;
    }
    .profile-heading .back {
        display: flex;
        align-items: center;
    }
    .profile-collapse {
        display: none;
    }
}
</style>

<style scoped>
.back,
.voice-button,
.send-button,
.profile-collapse {
    min-width: var(--control-height);
    min-height: var(--control-height);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex: none;
}
.attach {
    min-width: var(--control-height);
    min-height: var(--control-height);
    display: flex;
    align-items: center;
    justify-content: center;
    flex: none;
}
.title {
    flex: 1;
}
.title b {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    font-size: 14px;
}
.title small {
    font-size: 12px;
}
.chat-heading {
    height: auto;
    min-height: 68px;
    flex-basis: auto;
    flex-wrap: wrap;
    padding: 10px 14px;
}
.actions {
    flex-wrap: wrap;
}
.search {
    height: var(--control-height);
}
.search input {
    font-size: 13px;
}
.retention {
    font-size: 12px;
}
.profile-form label {
    font-size: 13px;
}
.profile-form input {
    min-height: var(--control-height);
    font-size: 14px;
}
.profile-form .full {
    margin-top: calc(var(--form-actions-space) - var(--form-field-gap));
    width: 100%;
}
.note-area textarea {
    font-size: 14px;
}
@media (max-width: 1023px) {
    .chat-heading {
        padding: 8px 10px;
        flex-wrap: nowrap;
    }
    .chat-heading .actions {
        flex: 0 0 auto;
        width: auto;
    }
    .title {
        max-width: none;
    }
    .title small {
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }
    .chat-heading .actions :deep(button) {
        font-size: 13px;
        min-height: 44px;
    }
    .back {
        display: inline-flex;
    }
    .profile-heading .back {
        display: inline-flex;
    }
    .attach,
    .flow-button,
    .voice-button,
    .send {
        min-width: 44px;
        min-height: 44px;
    }
    .composer {
        gap: 4px;
    }
    .composer textarea {
        min-width: 0;
        font-size: 16px;
    }
}
@media (max-width: 359px) {
    .composer {
        margin-inline: 4px;
        padding-inline: 4px;
    }
    .composer textarea {
        padding-inline: 8px;
    }
    .composer textarea::placeholder {
        font-size: 14px;
    }
}
@media (min-width: 1024px) {
    .chat-heading .back {
        display: none;
    }
}
</style>

<style scoped>
.message-preview {
    display: block;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    max-width: 100%;
}
</style>

<style>
@media (max-width: 1023px) {
    .conversation-filter-dialog {
        top: auto !important;
        bottom: max(
            0px,
            calc(
                100dvh - var(--visible-viewport-top, 0px) -
                    var(--visible-viewport-height, 100dvh)
            )
        ) !important;
        left: 0 !important;
        --tw-translate-x: 0px !important;
        --tw-translate-y: 0px !important;
        transform: none !important;
        width: 100% !important;
        max-width: none !important;
        max-height: calc(
            var(--visible-viewport-height, 100dvh) -
                max(16px, env(safe-area-inset-top))
        ) !important;
        border-radius: var(--radius-dialog) var(--radius-dialog) 0 0;
        padding-bottom: max(20px, env(safe-area-inset-bottom));
    }
    .chat-heading .back,
    .profile-heading .back {
        min-width: 44px;
        min-height: 44px;
    }
}
@media (prefers-reduced-motion: no-preference) {
    @media (max-width: 1023px) {
        .chat-pane:not(.mobile-hidden),
        .list-pane:not(.mobile-hidden),
        .profile-pane.profile-mobile-open {
            animation: pane-enter 160ms ease-out;
        }
    }
}
@keyframes pane-enter {
    from {
        opacity: 0;
    }
    to {
        opacity: 1;
    }
}
</style>

<style scoped>
.conversations-title {
    margin: 16px 12px 0;
    font-size: 20px;
    font-weight: 600;
    letter-spacing: -0.025em;
}
.thread-list {
    padding: 4px 8px 12px;
}
.thread {
    min-height: 64px;
    margin-bottom: 8px;
    border: 1px solid var(--border);
    border-radius: var(--radius-card);
}
.thread.chosen {
    box-shadow: inset 3px 0 var(--primary);
}
.thread:focus-visible {
    outline-offset: -2px;
}
.thread-main {
    grid-template-columns: minmax(0, 1fr);
    gap: 4px;
}
.thread-top b {
    min-width: 0;
    font-size: 14px;
}
.thread-time small,
.thread-bottom small,
.thread-bottom em,
.message-preview {
    font-size: 12px;
}
.thread-bottom {
    flex-wrap: wrap;
}
.note {
    padding: 12px;
    border-inline-start: 3px solid var(--warning);
    background: var(--warning-soft);
}

@media (max-width: 1023px) {
    .conversations-title {
        margin-inline: 16px;
        font-size: 24px;
    }
    .thread-list {
        padding-inline: 12px;
    }
}
</style>

<style scoped>
.conversations-heading p,
.assignment-segments,
.thread-channel {
    display: none;
}
@media (max-width: 1023px) {
    .list-pane {
        background: color-mix(in srgb, var(--accent) 27%, var(--background));
    }
    .conversations-heading {
        padding: 16px var(--page-gutter) 12px;
    }
    .conversations-title {
        margin: 0;
        font-size: 28px;
        line-height: 1.2;
        font-weight: 700;
    }
    .conversations-heading p {
        display: block;
        margin-top: 4px;
        color: var(--text-secondary);
        font-size: 14px;
    }
    .assignment-segments {
        display: grid;
        grid-template-columns: 1fr 1fr 1.35fr;
        gap: 4px;
        margin: 0 var(--page-gutter);
        padding: 4px;
        border: 1px solid var(--border);
        border-radius: var(--radius-card);
        background: var(--card);
    }
    .assignment-segments button {
        min-width: 0;
        min-height: 44px;
        border-radius: var(--radius);
        color: var(--text-secondary);
        font-size: 13px;
        font-weight: 600;
    }
    .assignment-segments button[aria-pressed='true'] {
        background: var(--primary);
        color: var(--primary-foreground);
    }
    .search-row {
        padding: 12px var(--page-gutter) 8px;
        border-bottom: 0;
    }
    .search {
        background: var(--card);
    }
    .thread-list {
        padding: 8px var(--page-gutter) 12px;
    }
    .thread {
        min-height: 72px;
        padding: 12px;
        gap: 12px;
        border-radius: 14px;
    }
    .thread .avatar {
        position: relative;
        width: 40px;
        height: 40px;
        background: var(--accent);
        color: var(--accent-foreground);
        overflow: visible;
        font-weight: 700;
    }
    .thread-channel {
        display: grid;
        place-items: center;
        position: absolute;
        right: -4px;
        bottom: -3px;
        width: 18px;
        height: 18px;
        border: 2px solid var(--card);
        border-radius: 50%;
        background: #15803d;
        color: #fff;
    }
    .thread-top b {
        font-size: 15px;
    }
    .thread .unread-dot {
        display: grid;
        place-items: center;
        min-width: 18px;
        width: auto;
        height: 18px;
        padding-inline: 4px;
        border-radius: 999px;
        color: var(--primary-foreground);
        font-size: 10px;
    }
    .thread .message-preview {
        display: -webkit-box;
        -webkit-box-orient: vertical;
        -webkit-line-clamp: 2;
        white-space: normal;
        color: var(--text-secondary);
    }
    .thread-bottom em {
        margin-inline-start: auto;
    }
}
</style>

<style scoped>
.thread-main {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    align-items: center;
    gap: 4px 8px;
}
.thread-top {
    grid-column: 1 / -1;
}
.thread-bottom {
    margin: 0;
}
.thread-bottom > small {
    display: none;
}
.message-preview {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.assignment-segments button span {
    border-radius: 999px;
    padding: 1px 5px;
    background: color-mix(in srgb, currentColor 12%, transparent);
}
</style>

<style scoped>
.assignment-segments {
    display: grid;
    grid-template-columns: 1fr 1fr 1.35fr;
    gap: 4px;
    padding: 4px;
    margin: 8px 12px;
    border: 1px solid var(--border);
    border-radius: 12px;
}
.assignment-segments button {
    min-height: 44px;
    border-radius: 9px;
    font-size: 12px;
    color: var(--foreground);
}
.assignment-segments button[aria-pressed='true'] {
    background: var(--primary);
    color: var(--primary-foreground);
}
</style>

<style scoped>
.thread .message-preview {
    display: block;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
</style>
