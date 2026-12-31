<script setup lang="ts">
import { Check, ChevronDown, Minus, Plus, Search, Tags, X } from '@lucide/vue';
import {
    PopoverClose,
    PopoverContent,
    PopoverPortal,
    PopoverRoot,
    PopoverTrigger,
} from 'reka-ui';
import { computed, ref } from 'vue';
import AppButton from '@/components/AppButton.vue';
import { Input } from '@/components/ui/input';
import { matchesQuery } from './search';

const props = defineProps<{
    tags: { id: number; name: string; color: string }[];
    disabled: boolean;
}>();
const emit = defineEmits<{ create: [name: string] }>();
const open = ref(false);
const add = defineModel<number[]>('add', { required: true });
const remove = defineModel<number[]>('remove', { required: true });
const trigger = ref<HTMLButtonElement>();
const search = ref('');
const filtered = computed(() => {
    const matches = matchesQuery(search.value);
    return props.tags.filter((tag) => matches(tag.name));
});
const actions = [
    {
        key: 'add',
        label: 'Adicionar',
        undo: 'Desfazer adição',
        icon: Plus,
        ids: add,
    },
    {
        key: 'remove',
        label: 'Remover',
        undo: 'Desfazer remoção',
        icon: Minus,
        ids: remove,
    },
] as const;
const selected = computed(() => {
    const names = new Map(props.tags.map((tag) => [tag.id, tag.name]));
    return actions.flatMap((action) =>
        action.ids.value.map((id) => ({
            id,
            name: names.get(id) ?? `Tag indisponível (#${id})`,
            action,
        })),
    );
});

function createFromSearch() {
    const name = search.value.trim();
    open.value = false;
    trigger.value?.focus();
    emit('create', name);
}

function toggle(id: number, key: 'add' | 'remove') {
    for (const action of actions) {
        const ids = action.ids;
        if (ids.value.includes(id)) {
            ids.value = ids.value.filter((value) => value !== id);
        } else if (action.key === key) {
            ids.value = [...ids.value, id];
        }
    }
}
</script>

<template>
    <div class="grid min-w-0 content-start gap-2 text-[13px]">
        <div
            class="flex flex-wrap items-center justify-between gap-x-2 font-medium"
        >
            <span>Tags do contato</span>
            <button
                v-if="tags.length"
                type="button"
                :disabled="disabled"
                class="-my-2 inline-flex items-center gap-1 rounded py-2 text-(--link) hover:underline"
                @click="emit('create', '')"
            >
                <Plus :size="14" aria-hidden="true" />Criar tag
            </button>
        </div>
        <PopoverRoot
            v-if="tags.length"
            v-model:open="open"
            @update:open="search = ''"
        >
            <PopoverTrigger as-child>
                <button
                    ref="trigger"
                    type="button"
                    class="flex min-h-(--control-height) items-center gap-2 rounded-lg border border-input bg-muted px-3 text-left text-sm hover:border-ring focus-visible:border-ring"
                    :disabled="disabled"
                >
                    <Tags
                        :size="16"
                        aria-hidden="true"
                        class="shrink-0 text-muted-foreground"
                    />
                    Adicionar ou remover tags
                    <ChevronDown
                        :size="16"
                        aria-hidden="true"
                        class="ml-auto shrink-0 text-muted-foreground"
                    />
                </button>
            </PopoverTrigger>
            <PopoverPortal>
                <PopoverContent
                    align="start"
                    :side-offset="6"
                    :collision-padding="16"
                    class="z-[120] grid max-h-(--reka-popover-content-available-height) w-[min(460px,calc(100vw-32px))] gap-2 overflow-auto rounded-xl border bg-popover p-3 text-popover-foreground shadow-lg"
                >
                    <div class="relative">
                        <Search
                            :size="16"
                            aria-hidden="true"
                            class="absolute top-1/2 left-3 -translate-y-1/2 text-muted-foreground"
                        />
                        <Input
                            v-model="search"
                            class="pl-9"
                            type="search"
                            placeholder="Buscar tag"
                            aria-label="Buscar tag"
                            :disabled="disabled"
                        />
                    </div>
                    <ul class="max-h-64 divide-y overflow-y-auto px-1">
                        <li
                            v-for="tag in filtered"
                            :key="tag.id"
                            class="flex flex-wrap items-center gap-2 py-2"
                        >
                            <span
                                class="flex min-w-0 flex-1 basis-28 items-center gap-2 text-sm wrap-anywhere"
                            >
                                <span
                                    class="size-2 shrink-0 rounded-full"
                                    :style="{ backgroundColor: tag.color }"
                                />
                                {{ tag.name }}
                            </span>
                            <div class="flex gap-1">
                                <button
                                    v-for="action in actions"
                                    :key="action.key"
                                    type="button"
                                    :disabled="disabled"
                                    :aria-pressed="
                                        action.ids.value.includes(tag.id)
                                    "
                                    :aria-label="`${action.label} tag ${tag.name}`"
                                    :class="action.key"
                                    class="tag-action flex min-h-11 items-center gap-1 rounded-lg border px-2 text-[13px] font-medium lg:min-h-9"
                                    @click="toggle(tag.id, action.key)"
                                >
                                    <component
                                        :is="
                                            action.ids.value.includes(tag.id)
                                                ? Check
                                                : action.icon
                                        "
                                        :size="15"
                                        aria-hidden="true"
                                    />
                                    {{ action.label }}
                                </button>
                            </div>
                        </li>
                    </ul>
                    <div
                        v-if="!filtered.length"
                        class="grid justify-items-center gap-2 p-2 text-sm text-muted-foreground"
                    >
                        <p>Nenhuma tag encontrada.</p>
                        <AppButton
                            variant="secondary"
                            size="sm"
                            :disabled="disabled"
                            @click="createFromSearch"
                        >
                            <Plus :size="15" aria-hidden="true" />Criar tag
                        </AppButton>
                    </div>
                    <div
                        class="flex items-center justify-between gap-2 border-t pt-2"
                    >
                        <span
                            class="text-[13px] text-muted-foreground"
                            aria-live="polite"
                        >
                            {{ selected.length }}
                            {{
                                selected.length === 1
                                    ? 'tag selecionada'
                                    : 'tags selecionadas'
                            }}
                        </span>
                        <PopoverClose as-child
                            ><AppButton size="sm"
                                >Concluir</AppButton
                            ></PopoverClose
                        >
                    </div>
                </PopoverContent>
            </PopoverPortal>
        </PopoverRoot>
        <AppButton
            v-else
            variant="secondary"
            :disabled="disabled"
            @click="emit('create', '')"
        >
            <Plus :size="16" aria-hidden="true" />Criar primeira tag
        </AppButton>
        <ul v-if="selected.length" class="flex flex-wrap gap-2">
            <li
                v-for="{ id, name, action } in selected"
                :key="`${action.key}-${id}`"
                :class="action.key"
                class="chip inline-flex max-w-full items-center gap-1.5 rounded-full border py-0.5 pr-0.5 pl-2.5"
            >
                <component
                    :is="action.icon"
                    :size="14"
                    aria-hidden="true"
                    class="shrink-0"
                />
                <span class="wrap-anywhere"
                    ><strong class="font-semibold">{{ action.label }}</strong>
                    {{ name }}</span
                >
                <button
                    type="button"
                    :aria-label="`${action.undo} da tag ${name}`"
                    :title="`${action.undo} da tag ${name}`"
                    :disabled="disabled"
                    class="grid size-9 shrink-0 place-items-center rounded-full hover:bg-current/10 lg:size-7"
                    @click="
                        toggle(id, action.key);
                        trigger?.focus();
                    "
                >
                    <X :size="15" aria-hidden="true" />
                </button>
            </li>
        </ul>
        <slot />
    </div>
</template>

<style scoped>
.add {
    --tone: var(--success);
    --tint: var(--success-soft);
}
.remove {
    --tone: var(--danger);
    --tint: var(--danger-soft);
}
.tag-action:hover {
    border-color: var(--tone);
}
.chip,
.tag-action[aria-pressed='true'] {
    color: var(--tone);
    background: var(--tint);
    border-color: color-mix(in srgb, var(--tone) 30%, transparent);
}
</style>
