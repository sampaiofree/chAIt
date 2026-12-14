<script setup lang="ts">
import { computed, ref } from 'vue';
import { Search, X, Plus, ChevronDown } from '@lucide/vue';
import {
    PopoverRoot,
    PopoverTrigger,
    PopoverPortal,
    PopoverContent,
    PopoverClose,
} from 'reka-ui';
import { Input } from '@/components/ui/input';
import { Checkbox } from '@/components/ui/checkbox';
const props = defineProps<{
    tags: { id: number; name: string; color?: string }[];
    disabled?: boolean;
}>();
const model = defineModel<number[]>({ default: () => [] });
const search = ref('');
const open = ref(false);
const selected = computed(() =>
    props.tags.filter((tag) => model.value.includes(tag.id)),
);
const filtered = computed(() =>
    props.tags.filter((tag) =>
        tag.name.toLocaleLowerCase().includes(search.value.toLocaleLowerCase()),
    ),
);
function toggle(id: number, checked: boolean) {
    model.value = checked
        ? [...new Set([...model.value, id])]
        : model.value.filter((value) => value !== id);
}
</script>
<template>
    <div class="lead-tag-picker">
        <div class="lead-tag-field" :class="{ disabled }">
            <div
                v-if="selected.length"
                class="lead-tag-selected"
                aria-label="Etiquetas selecionadas"
            >
                <span
                    v-for="tag in selected"
                    :key="tag.id"
                    class="lead-tag-chip"
                >
                    <span
                        class="lead-tag-dot"
                        :style="{
                            backgroundColor:
                                tag.color || 'var(--muted-foreground)',
                        }"
                        aria-hidden="true"
                    />
                    <span class="lead-tag-chip-name">{{ tag.name }}</span>
                    <button
                        type="button"
                        class="lead-tag-remove"
                        :aria-label="`Remover etiqueta ${tag.name}`"
                        :disabled="disabled"
                        @click="toggle(tag.id, false)"
                    >
                        <X :size="14" aria-hidden="true" />
                    </button>
                </span>
            </div>
            <PopoverRoot v-model:open="open" @update:open="search = ''">
                <PopoverTrigger
                    type="button"
                    class="lead-tag-trigger"
                    :disabled="disabled"
                    :aria-label="
                        selected.length
                            ? 'Adicionar etiquetas'
                            : 'Selecionar etiquetas'
                    "
                >
                    <Plus
                        v-if="selected.length"
                        :size="16"
                        aria-hidden="true"
                    />
                    <span>{{
                        selected.length ? 'Adicionar' : 'Selecionar etiquetas…'
                    }}</span>
                    <ChevronDown :size="16" aria-hidden="true" />
                </PopoverTrigger>
                <PopoverPortal>
                    <PopoverContent
                        class="lead-tag-popover"
                        align="start"
                        :side-offset="8"
                        :collision-padding="16"
                        aria-label="Selecionar etiquetas"
                    >
                        <div class="lead-search">
                            <Search :size="16" aria-hidden="true" /><Input
                                v-model="search"
                                type="search"
                                placeholder="Buscar etiquetas"
                                aria-label="Buscar etiquetas"
                                :disabled="disabled"
                            />
                        </div>
                        <div class="lead-tag-options">
                            <label
                                v-for="tag in filtered"
                                :key="tag.id"
                                class="form-checkbox"
                                ><Checkbox
                                    :model-value="model.includes(tag.id)"
                                    :disabled="disabled"
                                    @update:model-value="
                                        toggle(tag.id, $event === true)
                                    "
                                /><span
                                    class="lead-tag-dot"
                                    :style="{
                                        backgroundColor:
                                            tag.color ||
                                            'var(--muted-foreground)',
                                    }"
                                />{{ tag.name }}</label
                            >
                            <p v-if="!filtered.length" class="form-help">
                                {{
                                    tags.length
                                        ? 'Nenhuma etiqueta encontrada.'
                                        : 'Nenhuma etiqueta cadastrada.'
                                }}
                            </p>
                        </div>
                        <div class="lead-tag-footer">
                            <span aria-live="polite"
                                >{{ selected.length }} selecionada{{
                                    selected.length === 1 ? '' : 's'
                                }}</span
                            >
                            <PopoverClose type="button" class="lead-tag-done"
                                >Concluir</PopoverClose
                            >
                        </div>
                    </PopoverContent>
                </PopoverPortal>
            </PopoverRoot>
        </div>
    </div>
</template>
<style scoped>
.lead-tag-field {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    min-height: 44px;
    padding: 6px;
    border: 1px solid var(--border);
    border-radius: 8px;
    background: var(--background);
}
.lead-tag-field:focus-within {
    border-color: var(--ring);
}
.lead-tag-field.disabled {
    opacity: 0.6;
}
.lead-tag-trigger {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    min-height: 32px;
    padding: 4px 8px;
    color: var(--muted-foreground);
    font-size: 14px;
    border-radius: 6px;
    cursor: pointer;
}
.lead-tag-trigger:hover:not(:disabled) {
    background: var(--muted);
    color: var(--foreground);
}
.lead-tag-trigger:disabled {
    cursor: not-allowed;
}
.lead-tag-popover {
    z-index: 100;
    display: grid;
    gap: 10px;
    width: min(340px, calc(100vw - 32px));
    max-height: var(--reka-popover-content-available-height);
    overflow: auto;
    padding: 12px;
    border: 1px solid var(--border);
    border-radius: 12px;
    background: var(--popover, var(--card));
    color: var(--popover-foreground, var(--foreground));
    box-shadow: 0 8px 24px rgb(0 0 0 / 12%);
}
.lead-tag-popover .lead-tag-options {
    display: grid;
    gap: 2px;
    overflow: auto;
    border: 0;
    padding: 0;
    max-height: 220px;
}
.lead-tag-popover .form-checkbox {
    display: flex;
    align-items: center;
    gap: 8px;
    min-height: 44px;
    font-size: 14px;
    padding: 8px;
    border-radius: 6px;
    overflow-wrap: anywhere;
    cursor: pointer;
}
.lead-tag-popover .form-checkbox:hover {
    background: var(--muted);
}
.lead-search {
    position: relative;
    min-width: 0;
}
.lead-search > svg {
    position: absolute;
    left: 12px;
    top: 50%;
    transform: translateY(-50%);
    color: var(--muted-foreground);
    pointer-events: none;
}
.lead-search > input {
    padding-left: 36px;
}
.form-help {
    padding: 12px 8px;
    font-size: 13px;
    color: var(--muted-foreground);
}
.lead-tag-footer {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    border-top: 1px solid var(--border);
    padding-top: 8px;
    font-size: 12px;
    color: var(--muted-foreground);
}
.lead-tag-done {
    min-height: 36px;
    padding: 6px 10px;
    border-radius: 6px;
    color: var(--primary);
    font-weight: 500;
    cursor: pointer;
}
.lead-tag-done:hover {
    background: var(--muted);
}
.lead-tag-trigger:focus-visible,
.lead-tag-done:focus-visible {
    outline: 2px solid var(--ring);
    outline-offset: 2px;
}
.lead-tag-selected {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
}
.lead-tag-chip {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    max-width: 100%;
    padding: 4px 4px 4px 10px;
    border: 1px solid var(--border);
    border-radius: 999px;
    background: var(--secondary);
    color: var(--secondary-foreground);
    font-size: 13px;
    font-weight: 500;
}
.lead-tag-chip-name {
    min-width: 0;
    overflow-wrap: anywhere;
}
.lead-tag-dot {
    display: inline-block;
    width: 7px;
    height: 7px;
    border-radius: 50%;
    flex-shrink: 0;
}
.lead-tag-remove {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    width: 28px;
    height: 28px;
    border: 0;
    border-radius: 50%;
    background: transparent;
    color: var(--muted-foreground);
    cursor: pointer;
}
.lead-tag-remove:hover:not(:disabled) {
    background: var(--accent);
    color: var(--accent-foreground);
}
.lead-tag-remove:focus-visible {
    outline: 2px solid var(--ring);
    outline-offset: 2px;
}
.lead-tag-remove:disabled {
    opacity: 0.5;
    cursor: not-allowed;
}
</style>
