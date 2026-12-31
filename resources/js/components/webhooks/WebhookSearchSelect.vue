<script setup lang="ts">
import { Check, ChevronDown, Search, X } from '@lucide/vue';
import {
    ComboboxAnchor,
    ComboboxContent,
    ComboboxInput,
    ComboboxItem,
    ComboboxItemIndicator,
    ComboboxPortal,
    ComboboxRoot,
    ComboboxTrigger,
} from 'reka-ui';
import { computed, ref, watch } from 'vue';
import type { WebhookOption } from './search';
import { matchesQuery } from './search';

const props = defineProps<{
    id: string;
    label: string;
    options: WebhookOption[];
    placeholder: string;
    empty?: string;
    unavailable?: string;
    disabled: boolean;
    clearable?: boolean;
    error?: string;
    hint?: string;
}>();
const model = defineModel<string>({ required: true });
const root = ref<{ highlightFirstItem: () => void }>();
const open = ref(false);
const query = ref('');
const selected = computed(() =>
    props.options.find((item) => item.value === model.value),
);
const display = computed(
    () => selected.value?.label ?? (model.value ? props.unavailable : ''),
);
const filtered = computed(() => {
    if (!query.value.trim()) return props.options;
    const matches = matchesQuery(query.value);
    return props.options.filter((item) => matches(item.label));
});
// The option list is filtered outside Reka, so highlight after Vue updates its items.
watch(
    query,
    () => {
        if (open.value) root.value?.highlightFirstItem();
    },
    { flush: 'post' },
);

function clearSelection() {
    if (open.value && query.value) {
        query.value = '';
    } else {
        model.value = '';
        open.value = false;
    }
    document.getElementById(props.id)?.focus();
}
</script>

<template>
    <div class="grid min-w-0 grid-cols-1 content-start gap-2 text-[13px]">
        <label :for="id" class="font-medium">{{ label }}</label>
        <ComboboxRoot
            ref="root"
            class="min-w-0"
            v-model="model"
            v-model:open="open"
            open-on-click
            ignore-filter
            :reset-search-term-on-blur="false"
            :reset-search-term-on-select="false"
            :disabled="disabled"
            @update:open="!$event && (query = '')"
        >
            <ComboboxAnchor
                class="flex min-h-(--control-height) min-w-0 items-center rounded-lg border bg-muted pl-3 focus-within:border-ring focus-within:ring-2 focus-within:ring-ring/30"
                :class="error ? 'border-destructive' : 'border-input'"
            >
                <Search
                    :size="15"
                    class="shrink-0 text-muted-foreground"
                    aria-hidden="true"
                />
                <div class="grid min-w-0 flex-1 grid-cols-1 items-center pl-2">
                    <span
                        v-if="display && !open"
                        aria-hidden="true"
                        class="pointer-events-none col-start-1 row-start-1 py-2 text-sm wrap-anywhere"
                        >{{ display }}</span
                    >
                    <ComboboxInput
                        :id="id"
                        :model-value="open ? query : display"
                        :placeholder="open ? 'Pesquisar…' : placeholder"
                        :title="display"
                        :aria-invalid="Boolean(error)"
                        :aria-describedby="
                            error || hint ? id + '-help' : undefined
                        "
                        spellcheck="false"
                        class="col-start-1 row-start-1 h-full min-h-[calc(var(--control-height)-2px)] w-full min-w-0 bg-transparent text-base outline-none placeholder:text-muted-foreground lg:text-sm"
                        :class="{
                            'text-transparent caret-transparent selection:bg-transparent':
                                display && !open,
                        }"
                        @input="
                            query = ($event.target as HTMLInputElement).value
                        "
                        @focus="($event.target as HTMLInputElement).select()"
                        @keydown.enter.prevent
                    />
                </div>
                <button
                    v-if="(open && query) || (clearable && model)"
                    type="button"
                    :disabled="disabled"
                    :aria-label="
                        open && query ? 'Limpar pesquisa' : `Limpar ${label}`
                    "
                    :title="
                        open && query ? 'Limpar pesquisa' : `Limpar ${label}`
                    "
                    class="grid size-8 shrink-0 place-items-center rounded-md text-muted-foreground hover:text-foreground"
                    @click="clearSelection"
                >
                    <X :size="15" aria-hidden="true" />
                </button>
                <ComboboxTrigger
                    :aria-label="`Opções de ${label}`"
                    class="grid h-9 w-9 shrink-0 place-items-center text-muted-foreground"
                >
                    <ChevronDown :size="16" aria-hidden="true" />
                </ComboboxTrigger>
            </ComboboxAnchor>
            <ComboboxPortal>
                <ComboboxContent
                    position="popper"
                    align="start"
                    :side-offset="5"
                    :collision-padding="12"
                    class="z-[120] max-h-[min(320px,var(--reka-combobox-content-available-height))] w-[max(300px,var(--reka-combobox-trigger-width))] max-w-[calc(100vw-24px)] overflow-y-auto overscroll-contain rounded-xl border bg-popover p-1 text-sm text-popover-foreground shadow-lg"
                >
                    <div
                        v-if="!filtered.length"
                        class="p-3 text-muted-foreground"
                        aria-live="polite"
                    >
                        {{
                            options.length
                                ? 'Nenhum resultado. Tente outro termo.'
                                : empty
                        }}
                    </div>
                    <ComboboxItem
                        v-for="option in filtered"
                        :key="option.value"
                        :value="option.value"
                        :text-value="option.label"
                        :aria-label="option.label"
                        :aria-description="option.detail"
                        class="flex min-h-11 shrink-0 cursor-pointer items-center gap-2 rounded-lg px-3 py-2 data-highlighted:bg-accent data-highlighted:text-accent-foreground"
                    >
                        <span class="min-w-0 flex-1 wrap-anywhere">{{
                            option.label
                        }}</span>
                        <span
                            v-if="option.detail"
                            class="rounded-md bg-muted px-1.5 py-0.5 text-xs text-(--text-secondary)"
                            >{{ option.detail }}</span
                        >
                        <ComboboxItemIndicator
                            ><Check :size="16" aria-hidden="true"
                        /></ComboboxItemIndicator>
                    </ComboboxItem>
                </ComboboxContent>
            </ComboboxPortal>
        </ComboboxRoot>
        <span
            v-if="error || hint"
            :id="id + '-help'"
            class="text-xs wrap-anywhere"
            :class="error ? 'form-error' : 'text-(--text-secondary)'"
            >{{ error || hint }}</span
        >
    </div>
</template>
