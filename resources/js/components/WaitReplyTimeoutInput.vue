<script setup lang="ts">
import { ref, watch } from 'vue';
import AppSelect from '@/components/AppSelect.vue';
import { Input } from '@/components/ui/input';

const model = defineModel<number | undefined>();
const units = [
    { label: 'Segundos', seconds: 1 },
    { label: 'Minutos', seconds: 60 },
    { label: 'Horas', seconds: 3600 },
];
const initial = model.value;
const unit = ref(
    initial && initial % 3600 === 0
        ? 3600
        : initial && initial % 60 === 0
          ? 60
          : 1,
);
const amount = ref(initial ? display(initial) : '');
const invalid = ref(false);

function display(seconds: number) {
    return String(Number((seconds / unit.value).toFixed(8))).replace('.', ',');
}

watch(model, (value) => {
    if (
        !invalid.value &&
        Math.round(Number(amount.value.replace(',', '.')) * unit.value) !==
            value
    ) {
        amount.value = value ? display(value) : '';
    }
});

function update(value: string | number | null) {
    amount.value = String(value ?? '');
    const normalized = amount.value.trim().replace(',', '.');
    const seconds = Math.round(Number(normalized) * unit.value);
    invalid.value =
        !/^\d+(\.\d+)?$/.test(normalized) ||
        !Number.isFinite(seconds) ||
        seconds < 60 ||
        seconds > 604800;
    if (!invalid.value) model.value = seconds;
}

function changeUnit() {
    if (model.value && !invalid.value) amount.value = display(model.value);
    else update(amount.value);
}
</script>

<template>
    <div class="duration-fields">
        <label class="field-label" for="wait-reply-timeout">
            Prazo para resposta
            <Input
                id="wait-reply-timeout"
                data-issue-field="timeout_seconds"
                :model-value="amount"
                inputmode="decimal"
                :aria-invalid="invalid"
                aria-describedby="wait-reply-timeout-help"
                @update:model-value="update"
            />
        </label>
        <label class="field-label" for="wait-reply-timeout-unit">
            Unidade
            <AppSelect
                id="wait-reply-timeout-unit"
                v-model.number="unit"
                aria-label="Unidade do prazo para resposta"
                @change="changeUnit"
            >
                <option
                    v-for="option in units"
                    :key="option.seconds"
                    :value="option.seconds"
                >
                    {{ option.label }}
                </option>
            </AppSelect>
        </label>
        <small
            id="wait-reply-timeout-help"
            :role="invalid ? 'alert' : undefined"
        >
            {{
                invalid
                    ? 'Informe um prazo entre 1 minuto e 7 dias.'
                    : 'De 1 minuto a 7 dias. O padrão é 24 horas.'
            }}
        </small>
    </div>
</template>

<style scoped>
.duration-fields {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(96px, 1fr);
    gap: 8px;
}
.field-label {
    display: grid;
    min-width: 0;
    gap: var(--form-label-gap);
    color: var(--muted-foreground);
    font-size: 13px;
    font-weight: 650;
}
small {
    grid-column: 1 / -1;
    font-size: 12px;
}
small[role='alert'] {
    color: var(--danger);
}
</style>
