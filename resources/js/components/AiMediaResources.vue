<script setup lang="ts">
import { computed, ref } from 'vue';
import { Plus, Search, Pencil, Trash2, Image } from '@lucide/vue';
import AppButton from '@/components/AppButton.vue';
import AppIconButton from '@/components/AppIconButton.vue';
import AppFormDialog from '@/components/AppFormDialog.vue';
import FlowMediaPreview from '@/components/FlowMediaPreview.vue';
import FlowFieldHelp from '@/components/FlowFieldHelp.vue';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';

type Media = {
    id: string;
    title?: string | null;
    asset_id?: number;
    media_type?: 'image' | 'video' | 'audio' | 'document';
    original_name?: string;
    instruction: string;
};
const props = defineProps<{
    items: Media[];
    disabled?: boolean;
    previewBaseUrl: string;
    name: (item: Media) => string;
    upload: (file: File, item: Media) => Promise<boolean>;
}>();
const emit = defineEmits<{ save: [item: Media]; remove: [id: string] }>();
const query = ref('');
const open = ref(false);
const busy = ref(false);
const draft = ref<Media>({ id: '', instruction: '' });
const initial = ref('');
const file = ref<File | null>(null);
const error = ref('');
const isNew = ref(false);
const dirty = computed(
    () => !!file.value || JSON.stringify(draft.value) !== initial.value,
);
const filtered = computed(() => {
    const search = query.value.trim().toLocaleLowerCase('pt-BR');
    return props.items.filter((item) =>
        [item.title, props.name(item), item.instruction].some((value) =>
            value?.toLocaleLowerCase('pt-BR').includes(search),
        ),
    );
});
function edit(item?: Media) {
    isNew.value = !item;
    draft.value = item
        ? { ...item }
        : { id: crypto.randomUUID(), instruction: '' };
    initial.value = JSON.stringify(draft.value);
    file.value = null;
    error.value = '';
    open.value = true;
}
function chooseFile(event: Event) {
    file.value = (event.target as HTMLInputElement).files?.[0] ?? null;
    error.value = '';
}
async function save() {
    if (props.disabled || busy.value) return;
    error.value = '';
    if (!draft.value.asset_id && !file.value) {
        error.value = 'Selecione um arquivo para esta mídia.';
        return;
    }
    if (!draft.value.instruction.trim()) {
        error.value = 'Descreva quando a IA deve enviar esta mídia.';
        return;
    }
    busy.value = true;
    try {
        if (file.value && !(await props.upload(file.value, draft.value)))
            return;
        if (props.disabled) return;
        emit('save', { ...draft.value });
        open.value = false;
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <section class="ai-media-section" data-issue-field="ai_media">
        <header class="resource-heading">
            <h3>
                Mídias <span class="resource-count">{{ items.length }}/20</span>
            </h3>
            <AppButton
                variant="secondary"
                :disabled="items.length >= 20"
                @click="edit()"
            >
                <Plus :size="16" aria-hidden="true" /> Adicionar mídia
            </AppButton>
        </header>
        <p class="resource-description">
            Materiais que a IA pode enviar durante a conversa.
        </p>
        <FlowFieldHelp label="Como as mídias são usadas?"
            >Até 20 arquivos de 20 MiB. Cada arquivo tem uma tentativa de envio
            por sessão, sem legenda.</FlowFieldHelp
        >
        <label v-if="items.length" class="media-search">
            <Search :size="16" aria-hidden="true" />
            <Input
                v-model="query"
                type="search"
                aria-label="Buscar mídia"
                placeholder="Buscar mídia..."
            />
        </label>
        <div v-if="!items.length" class="media-empty">
            <Image :size="24" aria-hidden="true" />
            <strong>Nenhuma mídia adicionada</strong>
            <p>Adicione materiais e indique quando a IA deve usá-los.</p>
        </div>
        <p v-else-if="!filtered.length" class="media-empty" role="status">
            Nenhuma mídia encontrada. Tente outro termo.
        </p>
        <div class="media-list">
            <article
                v-for="item in filtered"
                :key="item.id"
                class="ai-media-card"
                :data-ai-resource-id="item.id"
            >
                <button
                    type="button"
                    class="media-edit"
                    :aria-label="`Editar mídia: ${item.title?.trim() || name(item)}`"
                    @click="edit(item)"
                >
                    <strong v-if="item.title?.trim()" class="media-title">{{
                        item.title
                    }}</strong>
                    <FlowMediaPreview
                        :asset-id="item.asset_id"
                        :media-type="item.media_type"
                        :original-name="name(item)"
                        :preview-base-url="previewBaseUrl"
                    />
                    <p class="media-instruction">
                        {{
                            item.instruction?.trim() ||
                            'Defina quando a IA deve enviar este material.'
                        }}
                    </p>
                    <span class="media-edit-label"
                        ><Pencil :size="14" aria-hidden="true" /> Editar
                        mídia</span
                    >
                </button>
                <AppIconButton
                    :label="`Remover mídia: ${item.title?.trim() || name(item)}`"
                    @click="emit('remove', item.id)"
                    ><Trash2 :size="16"
                /></AppIconButton>
            </article>
        </div>
    </section>
    <AppFormDialog
        v-model:open="open"
        :title="isNew ? 'Adicionar mídia' : 'Editar mídia'"
        description="Defina o material e a situação em que a IA deve enviá-lo."
        placement="right"
        :busy="busy"
        :dirty="dirty"
    >
        <template #default="{ close }">
            <form @submit.prevent="save">
                <fieldset class="media-form" :disabled="busy || disabled">
                    <label class="field-label"
                        >Nome da mídia
                        <Input
                            v-model="draft.title"
                            maxlength="120"
                            placeholder="Ex.: Modelo do certificado"
                        />
                    </label>
                    <div v-if="draft.asset_id">
                        <FlowMediaPreview
                            :asset-id="draft.asset_id"
                            :media-type="draft.media_type"
                            :original-name="name(draft)"
                            :preview-base-url="previewBaseUrl"
                        />
                    </div>
                    <label class="field-label"
                        >{{ draft.asset_id ? 'Substituir arquivo' : 'Arquivo' }}
                        <input
                            type="file"
                            accept=".jpg,.jpeg,.png,.webp,.gif,.mp4,.mp3,.ogg,.pdf,.doc,.docx,.xls,.xlsx,.txt"
                            @change="chooseFile"
                        />
                    </label>
                    <small
                        >Até 20 MiB por arquivo. O envio é feito ao salvar a
                        mídia.</small
                    >
                    <label class="field-label"
                        >Quando a IA deve enviar esta mídia?
                        <Textarea
                            v-model="draft.instruction"
                            maxlength="2000"
                            rows="6"
                            placeholder="Ex.: enviar quando o cliente perguntar sobre o certificado ou sua aparência."
                            aria-describedby="media-instruction-help"
                        />
                    </label>
                    <small id="media-instruction-help"
                        >Descreva a situação em que a IA deve utilizar este
                        material.</small
                    >
                    <p v-if="error" role="alert" class="media-error">
                        {{ error }}
                    </p>
                </fieldset>
                <div class="form-actions">
                    <AppButton
                        variant="secondary"
                        :disabled="busy"
                        @click="close()"
                        >Cancelar</AppButton
                    >
                    <AppButton type="submit" :loading="busy" :disabled="busy"
                        >Salvar mídia</AppButton
                    >
                </div>
            </form>
        </template>
    </AppFormDialog>
</template>

<style scoped>
.ai-media-section {
    min-width: 0;
}
.resource-heading {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 12px;
}
.resource-heading h3 {
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 15px;
    font-weight: 600;
}
.resource-count {
    border-radius: 6px;
    padding: 2px 6px;
    background: var(--muted);
    color: var(--muted-foreground);
    font-size: 12px;
}
.resource-description {
    margin-block: 8px;
    color: var(--muted-foreground);
    font-size: 13px;
}
.media-search {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-block: 16px;
    color: var(--muted-foreground);
}
.media-list {
    display: grid;
    gap: 10px;
    margin-top: 12px;
}
.ai-media-card {
    display: flex;
    align-items: start;
    gap: 4px;
    padding: 12px;
    border: 1px solid var(--border);
    border-radius: 12px;
    background: var(--card);
}
.ai-media-card:hover {
    border-color: var(--primary);
}
.media-edit {
    display: grid;
    flex: 1;
    min-width: 0;
    gap: 8px;
    text-align: left;
    cursor: pointer;
    border-radius: 4px;
}
.media-title {
    overflow-wrap: anywhere;
    font-size: 14px;
}
.media-instruction {
    color: var(--muted-foreground);
    font-size: 13px;
    display: -webkit-box;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
    overflow: hidden;
    overflow-wrap: anywhere;
}
.media-edit-label {
    display: flex;
    align-items: center;
    gap: 6px;
    color: var(--link);
    font-size: 12px;
    min-height: 24px;
}
.media-empty {
    display: grid;
    justify-items: center;
    gap: 8px;
    padding: 24px 12px;
    margin-top: 16px;
    border: 1px dashed var(--border);
    border-radius: 12px;
    text-align: center;
    color: var(--muted-foreground);
    font-size: 13px;
}
.media-form {
    display: grid;
    gap: 12px;
    border: 0;
    padding: 0;
    min-width: 0;
}
.media-form input[type='file'] {
    width: 100%;
    min-width: 0;
    font-size: 13px;
}
.media-form small {
    color: var(--muted-foreground);
    font-size: 13px;
}
.media-error {
    color: var(--destructive);
    font-size: 13px;
}
</style>
