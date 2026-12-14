<script setup lang="ts">
import AppButton from '@/components/AppButton.vue';
import AiHttpToolForm from '@/components/AiHttpToolForm.vue';
import { newHttpTool, type AiHttpTool } from '@/lib/aiHttpTools';
const props = defineProps<{
    items: AiHttpTool[];
    fields: { id: number; name: string; type: string }[];
}>();
const emit = defineEmits<{ change: [items: AiHttpTool[]] }>();
function changed() {
    emit('change', props.items);
}
function add() {
    emit('change', [...props.items, newHttpTool()]);
}
function remove(id: string) {
    emit(
        'change',
        props.items.filter((item) => item.id !== id),
    );
}
</script>

<template>
    <section class="http-tools" data-issue-field="ai_tools">
        <header>
            <h3>
                Ferramentas HTTP <small>{{ items.length }}/20</small>
            </h3>
            <AppButton
                variant="secondary"
                :disabled="items.length >= 20"
                @click="add"
                >Adicionar ferramenta</AppButton
            >
        </header>
        <p>
            A IA pode consultar ou executar operações em APIs durante esta
            conversa. Use POST para dados sensíveis. A API deve verificar
            identidade, autorização e idempotência de negócio.
        </p>
        <p v-if="!items.length">Nenhuma ferramenta HTTP configurada.</p>
        <AiHttpToolForm
            v-for="tool in items"
            :key="tool.id"
            :tool="tool"
            :fields="fields"
            @change="changed"
            @remove="remove"
        />
    </section>
</template>

<style scoped>
.http-tools {
    display: grid;
    gap: 1rem;
    margin-top: 1rem;
}
header {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 0.75rem;
}
h3,
h4 {
    font-weight: 600;
}
small,
p {
    color: var(--muted-foreground);
    font-size: 0.85rem;
}
details {
    border: 1px solid var(--border);
    border-radius: 0.75rem;
    padding: 1rem;
}
summary {
    cursor: pointer;
    font-weight: 600;
}
.http-form {
    display: grid;
    gap: 0.85rem;
    padding-top: 1rem;
}
label {
    display: grid;
    gap: 0.35rem;
    font-size: 0.85rem;
}
.http-row,
.http-parameter {
    display: grid;
    gap: 0.75rem;
    padding: 0.75rem;
    border: 1px solid var(--border);
    border-radius: 0.5rem;
}
</style>
