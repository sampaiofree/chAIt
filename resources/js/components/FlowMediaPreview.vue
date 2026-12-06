<script setup lang="ts">
import { FileText, Image, Mic, Video } from '@lucide/vue';
import { computed, ref, watch } from 'vue';

const props = defineProps<{
    assetId?: number;
    mediaType?: string;
    originalName?: string;
    previewBaseUrl: string;
}>();
const failed = ref(false);
const source = computed(() =>
    props.assetId && props.mediaType === 'image'
        ? `${props.previewBaseUrl}/${props.assetId}/preview`
        : null,
);
watch(source, () => {
    failed.value = false;
});
const label = computed(
    () =>
        ({
            image: 'Imagem',
            video: 'Vídeo',
            audio: 'Áudio',
            document: 'Documento',
        })[props.mediaType ?? ''] ?? 'Arquivo',
);
const icon = computed(
    () =>
        ({ image: Image, video: Video, audio: Mic })[props.mediaType ?? ''] ??
        FileText,
);
</script>

<template>
    <div class="flow-media-preview" :data-media-type="mediaType || 'file'">
        <div class="media-thumbnail">
            <img
                v-if="source && !failed"
                :src="source"
                :alt="`Prévia de ${originalName || 'imagem'}`"
                width="64"
                height="64"
                loading="lazy"
                decoding="async"
                :draggable="false"
                @error="failed = true"
            />
            <component v-else :is="icon" :size="26" aria-hidden="true" />
        </div>
        <div class="media-description">
            <span class="media-type">{{ label }}</span>
            <span class="media-name" :title="originalName">{{
                originalName || 'Selecione um arquivo'
            }}</span>
            <small v-if="failed">Arquivo indisponível</small>
            <small v-else-if="!assetId && originalName">Arquivo pendente</small>
        </div>
    </div>
</template>

<style scoped>
.flow-media-preview {
    display: flex;
    align-items: center;
    gap: 10px;
    min-width: 0;
}
.media-thumbnail {
    display: flex;
    align-items: center;
    justify-content: center;
    flex: 0 0 64px;
    width: 64px;
    height: 64px;
    overflow: hidden;
    border: 1px solid var(--border);
    border-radius: var(--radius);
    background: var(--secondary);
    color: var(--muted-foreground);
}
.media-thumbnail img {
    display: block;
    width: 64px;
    height: 64px;
    object-fit: contain;
}
.media-description {
    display: grid;
    min-width: 0;
    gap: 3px;
}
.media-type,
.media-description small {
    color: var(--muted-foreground);
    font-size: 10px;
}
.media-name {
    color: var(--foreground);
    font-size: 12px;
    overflow-wrap: anywhere;
    display: -webkit-box;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
    overflow: hidden;
}
</style>
