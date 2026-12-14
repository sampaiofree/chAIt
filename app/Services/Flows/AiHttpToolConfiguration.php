<?php

namespace App\Services\Flows;

use App\Models\AiHttpSecret;
use App\Models\Flow;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AiHttpToolConfiguration
{
    public const BLOCKED_HEADERS = ['host', 'content-length', 'transfer-encoding', 'connection', 'proxy-authorization', 'proxy-connection', 'te', 'trailer', 'upgrade', 'expect', 'idempotency-key'];

    public static function functionName(string $id): string
    {
        return 'http_'.str_replace('-', '', strtolower($id));
    }

    public static function rules(): array
    {
        return [
            'ai_tools' => ['sometimes', 'array', 'list', 'max:20'],
            'ai_tools.*' => ['array:id,name,instruction,method,url,headers,parameters'],
            'ai_tools.*.id' => ['required', 'uuid'],
            'ai_tools.*.name' => ['present', 'nullable', 'string', 'max:120'],
            'ai_tools.*.instruction' => ['present', 'nullable', 'string', 'max:2000'],
            'ai_tools.*.method' => ['required', 'in:GET,POST,PUT,PATCH,DELETE'],
            'ai_tools.*.url' => ['present', 'nullable', 'string', 'max:4000'],
            'ai_tools.*.headers' => ['present', 'array', 'list', 'max:10'],
            'ai_tools.*.headers.*' => ['array:key,secret_ref,value'],
            'ai_tools.*.headers.*.key' => ['present', 'nullable', 'string', 'max:120'],
            'ai_tools.*.headers.*.secret_ref' => ['sometimes', 'nullable', 'uuid'],
            'ai_tools.*.headers.*.value' => ['sometimes', 'nullable', 'string', 'max:4000', 'not_regex:/[\x00-\x1f\x7f]/'],
            'ai_tools.*.parameters' => ['present', 'array', 'list', 'max:30'],
            'ai_tools.*.parameters.*' => ['array:key,source,instruction,field_id,value'],
            'ai_tools.*.parameters.*.key' => ['present', 'nullable', 'string', 'max:120'],
            'ai_tools.*.parameters.*.source' => ['required', 'in:ai,field,fixed'],
            'ai_tools.*.parameters.*.instruction' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'ai_tools.*.parameters.*.field_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'ai_tools.*.parameters.*.value' => ['sometimes', 'nullable', 'string', 'max:4000'],
        ];
    }

    public function validate(array $data, bool $complete = false, ?Flow $flow = null): void
    {
        Validator::make($data, self::rules())->validate();
        $ids = $names = [];
        foreach ($data['ai_tools'] ?? [] as $i => $tool) {
            $path = 'ai_tools.'.$i;
            $fail = fn (string $message) => throw ValidationException::withMessages([$path => $message]);
            $id = strtolower($tool['id']);
            $name = mb_strtolower(trim($tool['name'] ?? ''));
            if (in_array($id, $ids, true) || ($name !== '' && in_array($name, $names, true))) {
                $fail('Use IDs e nomes únicos nas ferramentas HTTP.');
            }
            $ids[] = $id;
            $names[] = $name;
            if ($complete && ($name === '' || trim($tool['instruction'] ?? '') === '' || trim($tool['url'] ?? '') === '')) {
                $fail('Preencha nome, instruções e URL da ferramenta HTTP.');
            }
            if (! empty($tool['url']) && ! app(AiHttpDestination::class)->validUrl($tool['url'])) {
                $fail('Informe um endpoint HTTPS público, sem credenciais, query string ou fragmento.');
            }
            $keys = [];
            foreach ($tool['headers'] as $header) {
                $key = strtolower($header['key'] ?? '');
                if (($key !== '' && (! preg_match('/^[!#$%&\x27*+.^_`|~0-9a-z-]+$/D', $key) || in_array($key, self::BLOCKED_HEADERS, true) || in_array($key, $keys, true))) || ($complete && $key === '')) {
                    $fail('Header inválido, repetido ou reservado ao transporte.');
                }
                $keys[] = $key;
                if ($complete && empty($header['secret_ref'])) {
                    $fail('Reconfigure os valores protegidos dos headers antes de ativar.');
                }
                if ($flow && ! empty($header['secret_ref']) && ! $this->secret($flow, $tool, $header)) {
                    $fail('Credencial HTTP indisponível para esta ferramenta e fluxo.');
                }
            }
            $keys = [];
            foreach ($tool['parameters'] as $parameter) {
                $key = $parameter['key'] ?? '';
                $allowed = match ($parameter['source']) {
                    'ai' => ['key', 'source', 'instruction'],
                    'field' => ['key', 'source', 'field_id'],
                    'fixed' => ['key', 'source', 'value'],
                };
                if (array_diff(array_keys($parameter), $allowed) || ($key !== '' && (! preg_match('/^[a-zA-Z_][a-zA-Z0-9_-]*$/D', $key) || in_array($key, $keys, true))) || ($complete && $key === '')) {
                    $fail('Parâmetro inválido ou repetido; use somente propriedades da origem escolhida.');
                }
                $keys[] = $key;
                if ($complete && match ($parameter['source']) {
                    'ai' => trim($parameter['instruction'] ?? '') === '',
                    'fixed' => trim($parameter['value'] ?? '') === '',
                    'field' => empty($parameter['field_id']),
                }) {
                    $fail('Complete todos os parâmetros da ferramenta HTTP.');
                }
                if ($flow && ! empty($parameter['field_id']) && ! $flow->workspace->contactCustomFields()->whereKey($parameter['field_id'])->exists()) {
                    $fail('Selecione um campo deste workspace.');
                }
            }
        }
    }

    public function secret(Flow $flow, array $tool, array $header): ?AiHttpSecret
    {
        return AiHttpSecret::where('workspace_id', $flow->workspace_id)->where('flow_id', $flow->id)
            ->where('tool_id', strtolower($tool['id']))->where('header_key', strtolower($header['key'] ?? ''))->find($header['secret_ref'] ?? '');
    }

    // Immutable credentials: a header edit creates a new reference, preserving running versions.
    public function protect(array $graph, Flow $flow): array
    {
        foreach ($graph['nodes'] as &$node) {
            if ($node['type'] !== 'ai') {
                continue;
            }
            try {
                $this->validate($node['data'], false, $flow);
            } catch (ValidationException $exception) {
                throw ValidationException::withMessages(['graph.nodes.'.$node['id'].'.ai_tools' => collect($exception->errors())->flatten()->first()]);
            }
            foreach ($node['data']['ai_tools'] ?? [] as $i => $tool) {
                foreach ($tool['headers'] as $j => $header) {
                    if (is_string($header['value'] ?? null) && $header['value'] !== '') {
                        $secret = AiHttpSecret::create(['id' => (string) Str::uuid(), 'workspace_id' => $flow->workspace_id,
                            'flow_id' => $flow->id, 'tool_id' => strtolower($tool['id']), 'header_key' => strtolower($header['key']), 'value' => $header['value']]);
                        $node['data']['ai_tools'][$i]['headers'][$j]['secret_ref'] = $secret->id;
                    }
                    unset($node['data']['ai_tools'][$i]['headers'][$j]['value']);
                }
            }
        }

        return $graph;
    }
}
