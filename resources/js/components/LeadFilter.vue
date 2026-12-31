<script setup lang="ts">
import { computed } from 'vue';
import LeadTagPicker from '@/components/LeadTagPicker.vue';
import AppButton from '@/components/AppButton.vue';
import { Input } from '@/components/ui/input';
import type {
    LeadFilters,
    LeadFilterCatalog,
    LeadCriterion,
} from '@/lib/leadFilters';
const model = defineModel<LeadFilters>({ required: true });
const attendance = computed({
    get: () => model.value.attendance ?? 'all',
    set: (value) => (model.value.attendance = value),
});
const window24h = computed({
    get: () => model.value.window_24h ?? 'all',
    set: (value) => (model.value.window_24h = value),
});
defineProps<{ catalog: LeadFilterCatalog; showSearch?: boolean }>();
const names: Record<string, string> = {
    tag: 'Etiqueta',
    custom: 'Campo personalizado',
    created_at: 'Cadastro',
    last_seen_at: 'Última interação local',
    human: 'Atendimento humano',
    active_flow: 'Fluxo ativo',
};
const labels: Record<string, string> = {
    has: 'Possui',
    not_has: 'Não possui',
    equals: 'É igual a',
    contains: 'Contém',
    after: 'A partir de',
    before: 'Até',
};
function operators(field: string) {
    return ['tag', 'human', 'active_flow'].includes(field)
        ? ['has', 'not_has']
        : field === 'custom'
          ? ['equals', 'contains']
          : ['after', 'before'];
}
function change(c: LeadCriterion) {
    c.operator = operators(c.field)[0];
    c.value = ['human', 'active_flow'].includes(c.field) ? 'true' : '';
    c.field_id = null;
}
function add() {
    model.value.criteria ??= [];
    model.value.criteria.push({ field: 'tag', operator: 'has', value: '' });
}
</script>
<template>
    <div class="lead-filter">
        <label v-if="showSearch"
            >Buscar nome ou telefone<Input v-model="model.search" type="search"
        /></label>
        <label
            >Atendimento humano<select v-model="attendance">
                <option value="all">Todos os leads</option>
                <option value="open">Com atendimento aberto</option>
                <option value="not_open">Sem atendimento aberto</option>
            </select>
            <small
                >Considera atendimentos abertos ou em andamento. Sem atendimento
                aberto inclui leads que nunca tiveram atendimento.</small
            >
        </label>
        <label
            >Janela de 24 horas<select v-model="window24h">
                <option value="all">Todos os leads</option>
                <option value="active">Dentro da janela de 24 horas</option>
                <option value="inactive">Fora da janela de 24 horas</option>
            </select>
            <small
                >Considera a última mensagem recebida do lead. Leads sem
                mensagens recebidas ficam fora da janela.</small
            >
        </label>
        <div class="tag-filter">
            <span>Etiquetas</span
            ><LeadTagPicker v-model="model.tag_ids" :tags="catalog.tags" />
        </div>
        <label
            >Combinar etiquetas<select v-model="model.tag_mode">
                <option value="or">Qualquer etiqueta (OU)</option>
                <option value="and">Todas as etiquetas (E)</option>
            </select></label
        >
        <label class="check"
            ><input v-model="model.untagged" type="checkbox" />Incluir leads sem
            etiqueta</label
        >
        <div class="dates">
            <label
                >Cadastrados a partir de<Input
                    v-model="model.from"
                    type="date" /></label
            ><label
                >Cadastrados até<Input
                    v-model="model.to"
                    type="date"
                    :min="model.from || undefined"
            /></label>
        </div>
        <label
            >Combinar critérios adicionais<select v-model="model.combine">
                <option value="and">Todos (E)</option>
                <option value="or">Qualquer um (OU)</option>
            </select></label
        >
        <div v-for="(c, i) in model.criteria" :key="i" class="criterion">
            <label
                >Campo<select v-model="c.field" @change="change(c)">
                    <option
                        v-for="(name, key) in names"
                        :key="key"
                        :value="key"
                    >
                        {{ name }}
                    </option>
                </select></label
            >
            <label
                >Operador<select v-model="c.operator">
                    <option
                        v-for="op in operators(c.field)"
                        :key="op"
                        :value="op"
                    >
                        {{ labels[op] }}
                    </option>
                </select></label
            >
            <label v-if="c.field === 'tag'"
                >Etiqueta<select v-model="c.value">
                    <option value="">Selecione</option>
                    <option
                        v-for="tag in catalog.tags"
                        :key="tag.id"
                        :value="String(tag.id)"
                    >
                        {{ tag.name }}
                    </option>
                </select></label
            >
            <template v-else-if="c.field === 'custom'"
                ><label
                    >Campo de texto<select v-model="c.field_id">
                        <option :value="null">Selecione</option>
                        <option
                            v-for="field in catalog.fields"
                            :key="field.id"
                            :value="field.id"
                        >
                            {{ field.name }}
                        </option>
                    </select></label
                ><label>Valor<Input v-model="c.value" maxlength="4000" /></label
            ></template>
            <label v-else-if="['created_at', 'last_seen_at'].includes(c.field)"
                >Data<Input v-model="c.value" type="date"
            /></label>
            <AppButton
                variant="ghost"
                :aria-label="`Remover critério ${i + 1}`"
                @click="model.criteria?.splice(i, 1)"
                >Remover</AppButton
            >
        </div>
        <AppButton
            variant="secondary"
            :disabled="(model.criteria?.length || 0) >= 50"
            @click="add"
            >Adicionar critério</AppButton
        >
        <small
            >Datas usam o fuso do workspace. Última interação considera apenas
            os metadados locais disponíveis.</small
        >
    </div>
</template>
<style scoped>
.lead-filter {
    min-width: 0;
    grid-template-columns: minmax(0, 1fr);
    display: grid;
    gap: 16px;
}
label {
    min-width: 0;
    max-width: 100%;
    display: grid;
    gap: 6px;
    font-size: 14px;
}
select {
    min-width: 0;
    min-height: var(--control-height);
    border: 1px solid var(--border);
    border-radius: 6px;
    background: var(--background);
    padding: 8px;
    width: 100%;
}
.check {
    display: flex;
    align-items: center;
    gap: 8px;
}
.dates,
.criterion {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    align-items: end;
}
.criterion {
    padding: 12px;
    border: 1px solid var(--border);
    border-radius: 8px;
}
small {
    color: var(--muted-foreground);
}
</style>
