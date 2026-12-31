<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import AppStatus from '@/components/AppStatus.vue';
import AgencyPage from '@/components/AgencyPage.vue';
import AppButton from '@/components/AppButton.vue';
import AppNotice from '@/components/AppNotice.vue';
import AppFormDialog from '@/components/AppFormDialog.vue';
import { Input } from '@/components/ui/input';
import { webhookRequest, WebhookRequestError } from '@/lib/webhooks';
import { registrationStates } from '@/lib/agencyRegistrations';
import type { RegistrationSummary } from '@/lib/agencyRegistrations';

defineProps<{ webhooks: RegistrationSummary[] }>();
const open = ref(false);
const name = ref('');
const busy = ref(false);
const error = ref('');
async function create() {
    if (busy.value) return;
    busy.value = true;
    error.value = '';
    try {
        const result = await webhookRequest<{ data: RegistrationSummary }>(
            '/agencia/cadastros-automaticos',
            'POST',
            { name: name.value },
        );
        open.value = false;
        router.visit(`/agencia/cadastros-automaticos/${result.data.id}`);
    } catch (e) {
        error.value =
            e instanceof WebhookRequestError
                ? e.fields.name || e.message
                : 'Não foi possível criar o webhook.';
    } finally {
        busy.value = false;
    }
}
</script>
<template>
    <Head title="Cadastros automáticos" />
    <AgencyPage
        title="Cadastros automáticos"
        description="Receba dados das suas plataformas e crie clientes com acesso ao seu ambiente."
    >
        <template #actions
            ><AppButton
                @click="
                    open = true;
                    name = '';
                    error = '';
                "
                >Novo webhook</AppButton
            ></template
        >
        <AppFormDialog
            :open="open"
            title="Novo webhook de cadastro"
            description="Crie uma URL para cada plataforma ou configuração de cadastro."
            :busy="busy"
            :dirty="!!name"
            @update:open="open = false"
        >
            <form class="grid gap-4" @submit.prevent="create">
                <label class="grid gap-2"
                    >Nome do webhook<Input
                        v-model="name"
                        :aria-invalid="Boolean(error)"
                        :aria-describedby="
                            error ? 'registration-name-error' : undefined
                        "
                        required
                        maxlength="120"
                        placeholder="Ex.: Compras aprovadas"
                /></label>
                <small
                    v-if="error"
                    id="registration-name-error"
                    class="form-error"
                    >{{ error }}</small
                >
                <AppNotice v-if="error" variant="error">{{ error }}</AppNotice>
                <AppButton type="submit" :loading="busy"
                    >Criar webhook</AppButton
                >
            </form>
        </AppFormDialog>
        <section class="panel" aria-label="Webhooks de cadastro">
            <article
                v-for="webhook in webhooks"
                :key="webhook.id"
                class="record"
            >
                <div class="record-info">
                    <strong>{{ webhook.name }}</strong
                    ><AppStatus
                        :tone="
                            webhook.status === 'active' ? 'success' : 'neutral'
                        "
                        >{{ registrationStates[webhook.status] }}</AppStatus
                    >
                </div>
                <Link
                    :href="`/agencia/cadastros-automaticos/${webhook.id}`"
                    :aria-label="`Configurar ${webhook.name}`"
                    >Configurar</Link
                >
            </article>
            <p v-if="!webhooks.length">
                Crie um webhook e envie um exemplo da sua plataforma para
                configurar o cadastro automático.
            </p>
        </section>
    </AgencyPage>
</template>
