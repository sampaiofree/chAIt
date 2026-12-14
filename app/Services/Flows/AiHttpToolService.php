<?php

namespace App\Services\Flows;

use App\Models\AiSession;
use App\Models\Contact;
use App\Models\FlowExecution;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

class AiHttpToolService
{
    public function execute(AiSession $session, array $call, AiTurnBudget $budget): array
    {
        $node = collect($session->execution->version->graph['nodes'])->firstWhere('id', $session->node_id);
        $tool = ($node['type'] ?? '') === 'ai' ? collect($node['data']['ai_tools'] ?? [])->first(fn ($tool) => AiHttpToolConfiguration::functionName($tool['id']) === $call['name']) : null;
        if (! $tool || ! AiSessionState::current($session)) {
            return ['status' => 'denied'];
        }
        $arguments = $call['arguments'];
        ksort($arguments);
        $callHash = hash_hmac('sha256', json_encode([$call['name'], $arguments], JSON_THROW_ON_ERROR), config('app.key'));
        $previous = DB::table('ai_session_actions')->where('ai_session_id', $session->id)->where('call_id', $call['call_id'])->first();
        if ($previous) {
            return $previous->http_call_hash === $callHash ? $this->replay($previous) : ['status' => 'denied'];
        }
        if (! extension_loaded('curl')) {
            return ['status' => 'error', 'reason' => 'http_transport_unavailable'];
        }
        try {
            app(AiHttpToolConfiguration::class)->validate(['ai_tools' => [$tool]], true, $session->execution->flow);
            $destination = app(AiHttpDestination::class)->resolve($tool['url']);
        } catch (Throwable) {
            return ['status' => 'error', 'reason' => 'invalid_configuration'];
        }
        $expected = array_column(array_filter($tool['parameters'], fn ($p) => $p['source'] === 'ai'), 'key');
        if (array_diff(array_keys($arguments), $expected) || array_diff($expected, array_keys($arguments))) {
            return ['status' => 'error', 'reason' => 'invalid_arguments'];
        }
        $snapshot = app(ContactTemplate::class)->snapshot($session->workspace_id, $session->contact_id);
        $payload = $missing = [];
        foreach ($tool['parameters'] as $parameter) {
            $value = match ($parameter['source']) {
                'ai' => $arguments[$parameter['key']] ?? null,
                'fixed' => $parameter['value'],
                'field' => $snapshot['custom'][$parameter['field_id']] ?? null,
            };
            if (! is_string($value) || trim($value) === '' || mb_strlen($value) > 4000) {
                $missing[] = $parameter['key'];
            } else {
                $payload[$parameter['key']] = $value;
            }
        }
        if ($missing) {
            return ['status' => 'error', 'reason' => 'missing_parameters', 'fields' => $missing,
                'instruction' => 'Use preencher_campo somente se o campo estiver autorizado e respeite allow_overwrite. Caso contrário siga as instruções do atendimento.'];
        }
        $headers = [];
        foreach ($tool['headers'] as $header) {
            $secret = app(AiHttpToolConfiguration::class)->secret($session->execution->flow, $tool, $header);
            if (! $secret) {
                return ['status' => 'denied'];
            }
            $headers[$header['key']] = $secret->value;
        }
        ksort($payload);
        $fingerprint = hash_hmac('sha256', json_encode([$tool, $payload], JSON_THROW_ON_ERROR), config('app.key'));
        $reserved = DB::transaction(function () use ($session, $call, $tool, $fingerprint, $callHash) {
            Contact::whereKey($session->contact_id)->lockForUpdate()->firstOrFail();
            FlowExecution::whereKey($session->flow_execution_id)->lockForUpdate()->first();
            AiSession::whereKey($session->id)->lockForUpdate()->first();
            if (! AiSessionState::current($session)) {
                return ['status' => 'inactive'];
            }
            $query = DB::table('ai_session_actions')->where('ai_session_id', $session->id);
            $previous = (clone $query)->where('call_id', $call['call_id'])->first();
            if (! $previous && $tool['method'] !== 'GET') {
                $previous = (clone $query)->where('http_fingerprint', $fingerprint)->first();
            }
            if ($previous) {
                if ($previous->http_fingerprint !== $fingerprint) {
                    return ['status' => 'denied'];
                }

                return $this->replay($previous);
            }
            DB::table('ai_session_actions')->insert(['workspace_id' => $session->workspace_id, 'ai_session_id' => $session->id,
                'call_id' => $call['call_id'], 'action' => $call['name'], 'result' => 'pending', 'http_fingerprint' => $fingerprint, 'http_call_hash' => $callHash,
                'created_at' => now(), 'updated_at' => now()]);

            return null;
        });
        if ($reserved !== null) {
            return $reserved;
        }
        $result = ['status' => 'inactive'];
        try {
            if (AiSessionState::current($session)) {
                if (! $budget->httpCall()) {
                    $result = ['status' => 'error', 'reason' => 'http_call_limit'];
                } else {
                    // No redirects, proxy environment or DNS lookup can replace the validated destination.
                    $request = Http::withHeaders($headers)->withHeaders(['Accept-Encoding' => 'identity'])->acceptJson()->timeout($budget->timeout(10))->connectTimeout(min(5, $budget->timeout(10)))
                        ->withOptions(['allow_redirects' => false, 'verify' => true, 'proxy' => '', 'decode_content' => false,
                            'curl' => [CURLOPT_RESOLVE => [$destination['resolve']]],
                            'on_headers' => function ($response) {
                                if ((int) $response->getHeaderLine('Content-Length') > 16384) {
                                    throw new \RuntimeException('response_too_large');
                                }
                            },
                            'progress' => function ($total, $downloaded) {
                                if ($downloaded > 16384) {
                                    throw new \RuntimeException('response_too_large');
                                }
                            }]);
                    if ($tool['method'] !== 'GET') {
                        $request = $request->withHeaders(['Idempotency-Key' => 'chait-'.$session->id.'-'.$fingerprint]);
                    }
                    if (! AiSessionState::current($session)) {
                        return ['status' => 'inactive'];
                    }
                    $response = $request->send($tool['method'], $tool['url'], [$tool['method'] === 'GET' ? 'query' : 'json' => $payload ?: (object) []]);
                    $body = $response->body();
                    if (strlen($body) > 16384) {
                        $result = ['status' => 'error', 'reason' => 'response_too_large', 'http_status' => $response->status()];
                    } else {
                        // Do not echo credentials, even if the destination reflects request headers.
                        foreach ($headers as $secret) {
                            $body = str_replace([$secret, trim(json_encode($secret), '"')], '[protected]', $body);
                        }
                        $data = json_decode($body, true, 32);
                        $result = ['status' => $response->successful() ? 'success' : 'error', 'http_status' => $response->status(),
                            'data' => json_last_error() === JSON_ERROR_NONE ? $data : mb_substr(preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', '', mb_convert_encoding($body, 'UTF-8', 'UTF-8')), 0, 4000)];
                    }
                }
            }
        } catch (AiTurnLimitException $exception) {
            $result = ['status' => 'uncertain', 'reason' => 'turn_limit'];
        } catch (Throwable) {
            $result = ['status' => 'uncertain', 'reason' => 'timeout_or_transport_error'];
        } finally {
            DB::table('ai_session_actions')->where('ai_session_id', $session->id)->where('call_id', $call['call_id'])
                ->update(['result' => $result['status'], 'http_output' => Crypt::encryptString(json_encode($result, JSON_THROW_ON_ERROR)),
                    'http_output_expires_at' => now()->addMinutes(15), 'updated_at' => now()]);
        }

        return AiSessionState::current($session) ? $result : ['status' => 'inactive'];
    }

    private function replay(object $previous): array
    {
        if ($previous->http_output && $previous->http_output_expires_at > now()->toDateTimeString()) {
            try {
                return json_decode(Crypt::decryptString($previous->http_output), true, 64, JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                // Lost/expired recovery data must never cause a second external operation.
            }
        }

        return ['status' => 'uncertain', 'reason' => 'already_attempted'];
    }
}
