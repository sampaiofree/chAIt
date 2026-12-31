<script setup lang="ts">
import AppButton from '@/components/AppButton.vue';
import AppSelect from '@/components/AppSelect.vue';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { changeHttpParameterSource, type AiHttpTool } from '@/lib/aiHttpTools';
defineProps<{
    tool: AiHttpTool;
    fields: { id: number; name: string; type: string }[];
}>();
const emit = defineEmits<{ change: []; remove: [id: string] }>();
function changed() {
    emit('change');
}
</script>
<template>
    <details open>
        <summary>
            {{ tool.name || 'Nova ferramenta' }} · {{ tool.method }}
        </summary>
        <div class="http-form">
            <label
                >Nome<Input
                    v-model="tool.name"
                    maxlength="120"
                    @input="changed"
            /></label>
            <label
                >Quando a IA deve usar<Textarea
                    v-model="tool.instruction"
                    maxlength="2000"
                    @input="changed"
            /></label>
            <label
                >Método<AppSelect v-model="tool.method" @change="changed"
                    ><option
                        v-for="method in [
                            'GET',
                            'POST',
                            'PUT',
                            'PATCH',
                            'DELETE',
                        ]"
                        :key="method"
                    >
                        {{ method }}
                    </option></AppSelect
                ></label
            >
            <label
                >Endpoint HTTPS<Input
                    v-model="tool.url"
                    type="url"
                    placeholder="https://api.exemplo.com/matriculas"
                    maxlength="4000"
                    @input="changed"
            /></label>
            <p>Use uma URL fixa, sem tokens, query string ou credenciais.</p>
            <h4>Headers protegidos</h4>
            <div v-for="(header, h) in tool.headers" :key="h" class="http-row">
                <label
                    >Nome do header<Input
                        v-model="header.key"
                        maxlength="120"
                        @input="
                            delete header.secret_ref;
                            changed();
                        "
                /></label>
                <label
                    >Valor protegido<Input
                        v-model="header.value"
                        type="password"
                        autocomplete="new-password"
                        maxlength="4000"
                        :placeholder="
                            header.secret_ref
                                ? '•••••••• (em branco preserva)'
                                : 'Configure o valor'
                        "
                        @input="changed"
                /></label>
                <p v-if="header.secret_ref" class="form-help">
                    Deixe o valor em branco para manter o que já está salvo. Se
                    mudar o nome do header, informe o valor novamente.
                </p>
                <AppButton
                    variant="secondary"
                    @click="
                        tool.headers.splice(h, 1);
                        changed();
                    "
                    >Remover header</AppButton
                >
            </div>
            <AppButton
                variant="secondary"
                :disabled="tool.headers.length >= 10"
                @click="
                    tool.headers.push({ key: '', value: '' });
                    changed();
                "
                >Adicionar header</AppButton
            >
            <h4>Parâmetros obrigatórios</h4>
            <div
                v-for="(parameter, p) in tool.parameters"
                :key="p"
                class="http-parameter"
            >
                <label
                    >Nome<Input
                        v-model="parameter.key"
                        maxlength="120"
                        @input="changed"
                /></label>
                <label
                    >Origem<AppSelect
                        v-model="parameter.source"
                        @change="
                            changeHttpParameterSource(parameter);
                            changed();
                        "
                        ><option value="ai">IA</option>
                        <option value="field">Campo do contato</option>
                        <option value="fixed">Valor fixo</option></AppSelect
                    ></label
                >
                <label v-if="parameter.source === 'ai'"
                    >Dado que a IA deve coletar<Textarea
                        v-model="parameter.instruction"
                        maxlength="2000"
                        @input="changed"
                /></label>
                <label v-else-if="parameter.source === 'field'"
                    >Campo<AppSelect
                        v-model="parameter.field_id"
                        @change="changed"
                        ><option :value="null">Selecione</option>
                        <option
                            v-for="field in fields"
                            :key="field.id"
                            :value="field.id"
                        >
                            {{ field.name }}
                        </option></AppSelect
                    ></label
                >
                <label v-else
                    >Valor fixo<Input
                        v-model="parameter.value"
                        maxlength="4000"
                        @input="changed"
                /></label>
                <AppButton
                    variant="secondary"
                    @click="
                        tool.parameters.splice(p, 1);
                        changed();
                    "
                    >Remover parâmetro</AppButton
                >
            </div>
            <AppButton
                variant="secondary"
                :disabled="tool.parameters.length >= 30"
                @click="
                    tool.parameters.push({
                        key: '',
                        source: 'ai',
                        instruction: '',
                    });
                    changed();
                "
                >Adicionar parâmetro</AppButton
            >
            <AppButton variant="secondary" @click="emit('remove', tool.id)"
                >Remover ferramenta</AppButton
            >
        </div>
    </details>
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
