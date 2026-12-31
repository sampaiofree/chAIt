<script setup lang="ts">
import AppNotice from '@/components/AppNotice.vue';
import AppStatus from '@/components/AppStatus.vue';
import AppButton from '@/components/AppButton.vue';
import { Input } from '@/components/ui/input';
import SettingsLayout from '@/layouts/SettingsLayout.vue';
import { Head } from '@inertiajs/vue3';
import { ref } from 'vue';

const props = defineProps<{
    workspace: { id: number; name: string };
    configured: boolean;
}>();
const configured = ref(props.configured);
const key = ref('');
const busy = ref(false);
const error = ref('');
const notice = ref('');
const endpoint = `/workspaces/${props.workspace.id}/openai`;

async function submit(method: 'PUT' | 'DELETE') {
    if (busy.value) return;
    busy.value = true;
    error.value = '';
    notice.value = '';
    try {
        const response = await fetch(endpoint, {
            method,
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN':
                    document.querySelector<HTMLMetaElement>(
                        'meta[name="csrf-token"]',
                    )?.content || '',
            },
            body:
                method === 'PUT'
                    ? JSON.stringify({ api_key: key.value })
                    : undefined,
        });
        const result = await response.json().catch(() => ({}));
        if (!response.ok)
            throw new Error(
                result.message || 'Não foi possível atualizar a integração.',
            );
        configured.value = result.data.configured;
        key.value = '';
        notice.value = configured.value
            ? 'Chave configurada para este workspace.'
            : 'Chave removida.';
    } catch (caught: any) {
        error.value = caught.message;
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <Head title="Integração OpenAI" />
    <SettingsLayout active="openai">
        <section>
            <small>{{ workspace.name }}</small>
            <h1>Integração OpenAI</h1>
            <p>
                Use a chave da sua conta OpenAI para o Assistente de Fluxos e os
                blocos IA deste workspace. O consumo ocorre nessa conta.
            </p>
            <article class="settings-card" :aria-busy="busy">
                <AppStatus :tone="configured ? 'success' : 'neutral'">{{
                    configured ? 'Chave configurada' : 'Chave não configurada'
                }}</AppStatus>
                <div class="form-field">
                    <label for="openai-key">Chave de API</label>
                    <Input
                        id="openai-key"
                        v-model="key"
                        type="password"
                        autocomplete="off"
                        placeholder="sk-…"
                        aria-describedby="openai-help"
                    />
                    <small id="openai-help" class="form-help">
                        {{
                            configured
                                ? 'A chave atual fica oculta. Cole uma nova chave e clique em “Substituir chave” para trocá-la neste workspace.'
                                : 'Cole a chave de API da sua conta OpenAI. Ela deve começar com sk-.'
                        }}
                    </small>
                </div>
                <div class="actions">
                    <AppButton
                        :disabled="busy || !key.trim()"
                        @click="submit('PUT')"
                    >
                        {{ configured ? 'Substituir chave' : 'Salvar chave' }}
                    </AppButton>
                    <AppButton
                        v-if="configured"
                        variant="danger"
                        :disabled="busy"
                        @click="submit('DELETE')"
                    >
                        Remover chave
                    </AppButton>
                </div>
                <AppNotice v-if="error" :key="error" variant="error">{{
                    error
                }}</AppNotice>
                <AppNotice v-if="notice" :key="notice" variant="success">{{
                    notice
                }}</AppNotice>
            </article>
        </section>
    </SettingsLayout>
</template>

<style scoped>
section > small {
    font-size: 12px;
    color: var(--muted-foreground);
    overflow-wrap: anywhere;
}
h1 {
    font-size: 24px;
    margin: 8px 0;
}
p {
    color: var(--muted-foreground);
    font-size: 14px;
    line-height: 1.5;
}
article {
    display: grid;
    gap: var(--form-field-gap);
}

.actions {
    margin-top: calc(var(--form-actions-space) - var(--form-field-gap));
    display: flex;
    gap: var(--form-button-gap);
    flex-wrap: wrap;
}
</style>
