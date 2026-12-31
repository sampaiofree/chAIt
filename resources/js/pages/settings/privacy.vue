<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import SettingsLayout from '@/layouts/SettingsLayout.vue';
import AppNotice from '@/components/AppNotice.vue';
import PrivatePhone from '@/components/PrivatePhone.vue';
import { usePrivacy } from '@/composables/usePrivacy';
const { enabled, saving, error, setEnabled } = usePrivacy();
</script>
<template>
    <Head title="Privacidade" />
    <SettingsLayout active="privacy">
        <section>
            <h1>Privacidade</h1>
            <p>
                Esta preferência vale para sua conta em todos os seus
                workspaces.
            </p>
            <div class="settings-card">
                <label class="privacy-option">
                    <input
                        type="checkbox"
                        role="switch"
                        aria-describedby="privacy-help"
                        :checked="enabled"
                        :disabled="saving"
                        @change="
                            setEnabled(
                                ($event.target as HTMLInputElement).checked,
                            )
                        "
                    />
                    <span
                        ><strong>Ocultar números de WhatsApp</strong
                        ><small
                            >Proteja os números dos seus leads durante gravações
                            e compartilhamentos de tela.</small
                        ></span
                    >
                </label>
                <p id="privacy-help">
                    Números em mensagens e imagens ainda podem aparecer.
                </p>
                <AppNotice v-if="error" variant="error">{{ error }}</AppNotice>
                <p v-if="saving" role="status">Salvando preferência…</p>
            </div>
            <div class="settings-card">
                <h2>Prévia da exibição</h2>
                <div
                    v-for="(person, index) in [
                        'Mariana Silva',
                        'Carlos Oliveira',
                        'Juliana Santos',
                    ]"
                    :key="person"
                    class="preview-person"
                >
                    <strong>{{ person }}</strong>
                    <PrivatePhone
                        :value="
                            [
                                '+55 (27) 99999-1234',
                                '+55 (11) 98888-5678',
                                '+55 (21) 97777-9012',
                            ][index]
                        "
                    />
                </div>
                <p>
                    Experimente ativar e desativar a opção acima. Os dados desta
                    prévia são fictícios.
                </p>
            </div>
        </section>
    </SettingsLayout>
</template>
<style scoped>
.privacy-option {
    display: flex;
    align-items: center;
    gap: 12px;
    cursor: pointer;
}
.privacy-option span,
.preview-person {
    display: grid;
    gap: 6px;
}
.privacy-option small,
p {
    color: var(--muted-foreground);
    font-size: 14px;
}
.preview-person {
    padding: 16px 0;
    border-bottom: 1px solid var(--border);
}
h2 {
    font-size: 16px;
    font-weight: 600;
}
#privacy-help {
    margin-top: var(--form-field-gap);
    padding: 12px;
    background: var(--warning-soft);
    border-radius: var(--radius);
    color: var(--foreground);
}
input {
    flex: none;
    width: 20px;
    height: 20px;
    accent-color: var(--primary);
}
</style>
