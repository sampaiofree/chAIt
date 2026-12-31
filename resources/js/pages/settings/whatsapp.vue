<script setup lang="ts">
import { usePrivacy } from '@/composables/usePrivacy';
const { phone: privatePhone } = usePrivacy();
import { providerFetch } from '@/lib/providerFetch';
import AppNotice from '@/components/AppNotice.vue';
import { openChatRealtime } from '@/lib/chatRealtime';
import AppButton from '@/components/AppButton.vue';
import SettingsLayout from '@/layouts/SettingsLayout.vue';
import { Head, usePage } from '@inertiajs/vue3';
import { onMounted, onUnmounted, ref } from 'vue';

type Connection = {
    status: string;
    phone: string | null;
    connected_at: string | null;
    provider_available: boolean;
    last_checked_at: string | null;
    profile_name: string | null;
    profile_pic_url: string | null;
    last_disconnect_at: string | null;
    last_disconnect_reason: string | null;
    qr_code?: string | null;
    pairing_code?: string | null;
};

const page = usePage<any>();
const workspace = page.props.workspace;
const connection = ref<Connection | null>(null);
const qrCode = ref('');
const pairingCode = ref('');
const busy = ref(false);
const error = ref('');
let timer = 0;
let pairingUntil = 0;
const realtimeEnabled = !!page.props.chatRealtime?.enabled;
let realtime: ReturnType<typeof openChatRealtime> | undefined;
const root = `/workspaces/${workspace.id}`;

async function api(path: string, init: RequestInit = {}) {
    const headers = new Headers(init.headers);
    headers.set(
        'X-CSRF-TOKEN',
        document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')
            ?.content || '',
    );
    headers.set('Accept', 'application/json');
    headers.set('Content-Type', 'application/json');
    if (
        realtimeEnabled &&
        init.method === 'POST' &&
        realtime &&
        !realtime.connected.value &&
        !(await realtime.ready)
    )
        throw new Error(
            'Aguarde o restabelecimento do tempo real antes de iniciar uma operação.',
        );
    const response = await providerFetch(path, {
        ...init,
        headers,
        credentials: 'same-origin',
    });
    const data = await response.json().catch(() => ({}));
    if (!response.ok)
        throw new Error(
            data.message || 'Não foi possível consultar a conexão.',
        );
    if (
        realtimeEnabled &&
        response.status === 202 &&
        data.data?.operation_id &&
        realtime
    ) {
        const outcome = await realtime.operation(data.data.operation_id);
        if (outcome.status !== 'completed')
            throw new Error(
                outcome.result?.message || 'Operação não confirmada.',
            );
        return outcome.result;
    }
    return data;
}

async function refresh(diagnostic = false) {
    try {
        const result = await api(
            `${root}/uazapi/${diagnostic ? 'diagnose' : 'connection'}`,
            diagnostic ? { method: 'POST', body: '{}' } : {},
        );
        connection.value = result.data;
        if (result.data?.status === 'connected') {
            qrCode.value = '';
            pairingCode.value = '';
        } else {
            qrCode.value = result.data?.qr_code || qrCode.value;
            pairingCode.value = result.data?.pairing_code || pairingCode.value;
        }
        error.value =
            result.data?.provider_available === false
                ? 'A Uazapi está temporariamente indisponível. O status exibido é o último conhecido.'
                : '';
    } catch (caught: any) {
        error.value = caught.message;
    }
}

async function connect() {
    if (busy.value) return;
    busy.value = true;
    error.value = '';
    try {
        const result = await api(`${root}/uazapi/connect`, {
            method: 'POST',
            body: '{}',
        });
        connection.value = {
            ...(connection.value || {}),
            status: 'connecting',
            provider_available: true,
        } as Connection;
        qrCode.value = result.data.qr_code || '';
        pairingCode.value = result.data.pairing_code || '';
        pairingUntil = Date.now() + 120000;
        await refresh();
    } catch (caught: any) {
        error.value = caught.message;
    } finally {
        busy.value = false;
    }
}

function date(value: string | null | undefined) {
    if (!value) return 'Não disponível';
    return new Intl.DateTimeFormat('pt-BR', {
        dateStyle: 'short',
        timeStyle: 'short',
    }).format(new Date(value));
}

function status(value?: string | null) {
    return (
        (
            {
                connected: 'Conectado',
                connecting: 'Aguardando leitura do QR Code',
                disconnected: 'Desconectado',
                hibernated: 'Pausado',
            } as Record<string, string>
        )[value || ''] ||
        value ||
        'Não conectado'
    );
}

onMounted(async () => {
    if (realtimeEnabled) {
        realtime = openChatRealtime(
            page.props.chatRealtime,
            page.props.auth.user.id,
            (event) => {
                if (
                    event.workspace_id === workspace.id &&
                    event.type === 'access.changed'
                ) {
                    connection.value = null;
                    qrCode.value = '';
                    pairingCode.value = '';
                    error.value =
                        'Suas permissões mudaram. Reabra as configurações.';
                    return;
                }
                if (
                    event.workspace_id === workspace.id &&
                    event.type === 'connection.changed'
                ) {
                    connection.value = {
                        ...connection.value,
                        ...event.data,
                    } as Connection;
                    if (event.data.status === 'connected') {
                        qrCode.value = '';
                        pairingCode.value = '';
                    }
                }
            },
        );
        await realtime.ready;
    }
    await refresh();
    timer = window.setInterval(() => {
        if (document.hidden) return;
        if (
            connection.value?.status === 'connecting' &&
            Date.now() < pairingUntil
        )
            void refresh(true);
        else if (!realtimeEnabled) void refresh();
    }, 5000);
});
onUnmounted(() => {
    window.clearInterval(timer);
    realtime?.close();
});
</script>

<template>
    <Head title="WhatsApp" />
    <SettingsLayout active="whatsapp">
        <section>
            <small class="workspace-name">{{ workspace.name }}</small>
            <h1>Conexão do WhatsApp</h1>
            <p>
                Conecte o número deste workspace para receber e responder
                conversas.
            </p>

            <article class="connection-card">
                <div class="connection-title">
                    <div role="status">
                        <span
                            class="status-dot"
                            :class="
                                connection?.status === 'connected'
                                    ? 'online'
                                    : 'offline'
                            "
                        ></span>
                        <strong>{{ status(connection?.status) }}</strong>
                    </div>
                    <AppButton :loading="busy" @click="connect">{{
                        busy
                            ? 'Aguarde…'
                            : connection?.status === 'connected'
                              ? 'Reconectar'
                              : 'Conectar com QR Code'
                    }}</AppButton>
                </div>
                <AppButton
                    v-if="realtimeEnabled"
                    class="connection-check"
                    variant="secondary"
                    :disabled="busy"
                    @click="refresh(true)"
                    >Verificar conexão</AppButton
                >
                <AppNotice v-if="realtimeEnabled" variant="warning">
                    Status conhecido pela última confirmação. Atualização
                    automática por eventos.
                </AppNotice>
                <AppNotice v-if="error" :key="error" variant="error">{{
                    error
                }}</AppNotice>
                <p
                    v-if="
                        connection?.status !== 'connected' &&
                        (qrCode || pairingCode)
                    "
                    class="pairing-help"
                >
                    No WhatsApp do celular, abra
                    <strong>Dispositivos conectados</strong> e escolha
                    <strong>Conectar dispositivo</strong>.
                    {{
                        qrCode
                            ? 'Aponte a câmera para o QR Code abaixo.'
                            : 'Use o código abaixo para concluir a conexão.'
                    }}
                </p>
                <img
                    v-if="qrCode && connection?.status !== 'connected'"
                    class="qr-code"
                    :src="
                        qrCode.startsWith('data:')
                            ? qrCode
                            : `data:image/png;base64,${qrCode}`
                    "
                    alt="QR Code para conexão do WhatsApp"
                />
                <p
                    v-if="pairingCode && connection?.status !== 'connected'"
                    class="pairing-code"
                >
                    Código de pareamento: <strong>{{ pairingCode }}</strong>
                </p>
                <div class="details">
                    <div>
                        <small>Número</small
                        ><strong>{{
                            privatePhone(connection?.phone, 'Não disponível')
                        }}</strong>
                    </div>
                    <div>
                        <small>Nome do perfil</small
                        ><strong>{{
                            connection?.profile_name || 'Não disponível'
                        }}</strong>
                    </div>
                    <div>
                        <small>Conectado desde</small
                        ><strong>{{ date(connection?.connected_at) }}</strong>
                    </div>
                    <div>
                        <small>Última verificação</small
                        ><strong>{{
                            date(connection?.last_checked_at)
                        }}</strong>
                    </div>
                    <div>
                        <small>Última desconexão</small
                        ><strong>{{
                            date(connection?.last_disconnect_at)
                        }}</strong>
                    </div>
                    <div>
                        <small>Motivo informado</small
                        ><strong>{{
                            connection?.last_disconnect_reason ||
                            'Não disponível'
                        }}</strong>
                    </div>
                </div>
                <img
                    v-if="connection?.profile_pic_url"
                    class="instance-avatar"
                    :src="connection.profile_pic_url"
                    alt="Foto do perfil conectado"
                />
            </article>
        </section>
    </SettingsLayout>
</template>

<style scoped>
section h1 {
    font-size: 24px;
    margin: 6px 0;
}
section > p {
    color: var(--muted-foreground);
    font-size: 13px;
    line-height: 1.5;
}
.workspace-name {
    font-size: 12px;
    color: var(--text-secondary);
    overflow-wrap: anywhere;
}
.connection-card {
    position: relative;
    margin-top: var(--section-gap);
    padding: var(--card-padding);
    border: 1px solid var(--border);
    border-radius: var(--radius-card);
    background: var(--card);
}
.connection-title {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 14px;
}
.connection-title > div {
    display: flex;
    align-items: center;
    gap: 9px;
}
.connection-title strong {
    font-size: 14px;
}
.status-dot {
    flex: none;
    width: 9px;
    height: 9px;
    border-radius: 50%;
    background: var(--warning);
}
.status-dot.online {
    background: var(--success);
}
.connection-check {
    margin-top: 12px;
}
.details {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: var(--form-field-gap);
    margin-top: var(--section-gap);
    padding-top: var(--section-gap);
    border-top: 1px solid var(--border);
}
.details div {
    display: grid;
    gap: 5px;
}
.details small {
    font-size: 12px;
    color: var(--text-secondary);
}
.details strong {
    font-size: 14px;
    font-weight: 500;
    color: var(--foreground);
    overflow-wrap: anywhere;
}
.instance-avatar {
    width: 58px;
    height: 58px;
    margin-top: 20px;
    border-radius: 50%;
    object-fit: cover;
}
.qr-code {
    display: block;
    width: min(100%, 224px);
    aspect-ratio: 1;
    object-fit: contain;
    margin: 12px auto 0;
    padding: 8px;
    background: var(--primary-foreground);
    border: 1px solid var(--border);
    border-radius: 8px;
}
.pairing-help {
    margin: var(--section-gap) auto 0;
    max-width: 54ch;
    text-wrap: balance;
    text-align: center;
    color: var(--foreground);
    font-size: 14px;
}
.pairing-code {
    margin-top: var(--form-button-gap);
    text-align: center;
    color: var(--text-secondary);
    font-size: 14px;
}
.pairing-code strong {
    display: inline-block;
    border-radius: var(--radius);
    background: var(--muted);
    color: var(--foreground);
    padding: 4px 8px;
    font-size: 16px;
    letter-spacing: 0.08em;
}
@media (max-width: 650px) {
    .details {
        grid-template-columns: 1fr;
    }
    .connection-title {
        align-items: flex-start;
        flex-direction: column;
    }
}
</style>
