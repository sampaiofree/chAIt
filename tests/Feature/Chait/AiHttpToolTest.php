<?php

use App\Models\AiHttpSecret;
use App\Models\AiSession;
use App\Models\Contact;
use App\Models\ContactCustomFieldValue;
use App\Models\Thread;
use App\Models\UazapiConnection;
use App\Models\User;
use App\Models\WorkspaceOpenAiIntegration;
use App\Services\Contacts\ContactResourceReferences;
use App\Services\FlowAssistant\AssistantTools;
use App\Services\Flows\AiActionService;
use App\Services\Flows\AiHttpDestination;
use App\Services\Flows\AiHttpToolConfiguration;
use App\Services\Flows\AiSessionService;
use App\Services\Flows\AiTurnBudget;
use App\Services\Flows\FlowCapabilities;
use App\Services\Flows\FlowRuntime;
use App\Services\Flows\FlowTransport;
use App\Services\Uazapi\UazapiGate;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

function httpTool(array $overrides = []): array
{
    return array_replace(['id' => '550e8400-e29b-41d4-a716-446655440000', 'name' => 'Realizar matrícula',
        'instruction' => 'Use quando solicitarem matrícula.', 'method' => 'POST', 'url' => 'https://school.example/api/enrol',
        'headers' => [], 'parameters' => [['key' => 'nome', 'source' => 'ai', 'instruction' => 'Nome completo'],
            ['key' => 'curso_id', 'source' => 'fixed', 'value' => '123']]], $overrides);
}

function httpFixture(array $tool): array
{
    Queue::fake();
    $user = User::factory()->create();
    $workspace = $user->fresh()->currentWorkspace;
    $contact = Contact::factory()->create(['workspace_id' => $workspace->id]);
    $connection = UazapiConnection::factory()->create(['workspace_id' => $workspace->id, 'status' => 'connected']);
    $thread = Thread::factory()->create(['workspace_id' => $workspace->id, 'contact_id' => $contact->id, 'uazapi_connection_id' => $connection->id,
        'status' => 'completed', 'human_opened_at' => null, 'assigned_to_user_id' => null]);
    $graph = ['schema_version' => 2, 'nodes' => [
        ['id' => 'start', 'type' => 'start', 'position' => ['x' => 0, 'y' => 0], 'data' => ['label' => 'Início']],
        ['id' => 'ai', 'type' => 'ai', 'position' => ['x' => 0, 'y' => 150], 'data' => ['label' => 'IA', ...FlowCapabilities::aiDefaults(), 'ai_prompt' => 'Atenda o aluno.', 'ai_tools' => [$tool]]],
    ], 'edges' => [['id' => 'edge', 'source' => 'start', 'sourceHandle' => 'next', 'target' => 'ai', 'targetHandle' => 'input']], 'viewport' => ['x' => 0, 'y' => 0, 'zoom' => 1]];
    $flow = $workspace->flows()->create(['name' => 'HTTP', 'graph' => $graph]);
    $graph = app(AiHttpToolConfiguration::class)->protect($graph, $flow);
    $flow->update(['graph' => $graph]);
    $version = $flow->versions()->create(['workspace_id' => $workspace->id, 'version' => 1, 'graph' => $graph, 'published_at' => now()]);
    $flow->update(['published_version_id' => $version->id, 'is_active' => true]);
    WorkspaceOpenAiIntegration::create(['workspace_id' => $workspace->id, 'api_key' => 'sk-test']);
    $execution = app(FlowRuntime::class)->start($version, $contact->id, $thread->id, $connection, 'test');
    app(FlowRuntime::class)->run($execution->id);
    $session = AiSession::where('flow_execution_id', $execution->id)->sole();

    return compact('user', 'workspace', 'contact', 'flow', 'version', 'session', 'execution', 'connection');
}

function httpCall(string $id = 'call-http', array $arguments = ['nome' => 'Ana']): array
{
    return ['call_id' => $id, 'name' => AiHttpToolConfiguration::functionName(httpTool()['id']), 'arguments' => $arguments];
}

beforeEach(function () {
    $this->mock(UazapiGate::class)->shouldReceive('acquire')->andReturnUsing(fn () => fn () => null);
    $destination = Mockery::mock(AiHttpDestination::class)->makePartial();
    $destination->shouldReceive('addresses')->andReturn(['93.184.216.34']);
    app()->instance(AiHttpDestination::class, $destination);
});

test('HTTP tools expose only AI arguments and stable identifiers', function () {
    $tool = httpTool(['headers' => [['key' => 'Authorization', 'secret_ref' => (string) Str::uuid()]]]);
    $function = collect(app(AiActionService::class)->tools(['ai_tools' => [$tool]]))->last();
    expect($function['name'])->toBe(httpCall()['name'])
        ->and(array_keys($function['parameters']['properties']))->toBe(['nome'])
        ->and($function['parameters']['required'])->toBe(['nome'])
        ->and(json_encode($function))->not->toContain('Authorization', 'secret_ref', 'https://', '123');
    $tool['name'] = 'Novo nome';
    expect(collect(app(AiActionService::class)->tools(['ai_tools' => [$tool]]))->last()['name'])->toBe($function['name']);
});

test('HTTP enrollment resolves three parameter sources and replays encrypted results without dispatch', function () {
    $f = httpFixture(httpTool(['headers' => [['key' => 'Authorization', 'value' => 'Bearer header-secret']]]));
    $field = $f['workspace']->contactCustomFields()->create(['name' => 'E-mail', 'type' => 'text']);
    $graph = $f['version']->graph;
    $graph['nodes'][1]['data']['ai_tools'][0]['parameters'][] = ['key' => 'email', 'source' => 'field', 'field_id' => $field->id];
    $f['version']->update(['graph' => $graph]);
    ContactCustomFieldValue::create(['workspace_id' => $f['workspace']->id, 'contact_id' => $f['contact']->id, 'field_id' => $field->id, 'value' => 'ana@example.com']);
    Http::fake(['school.example/*' => Http::response(['link' => 'https://school.example/activate/one', 'echo' => 'Bearer header-secret'])]);
    $service = app(AiActionService::class);
    $result = $service->execute($f['session'], httpCall(), new AiTurnBudget);
    expect($result['status'])->toBe('success')->and($result['data']['echo'])->toBe('[protected]');
    Http::assertSent(fn ($r) => $r->method() === 'POST' && $r['nome'] === 'Ana' && $r['email'] === 'ana@example.com' && $r['curso_id'] === '123' && $r->hasHeader('Authorization', 'Bearer header-secret') && $r->hasHeader('Idempotency-Key'));
    ContactCustomFieldValue::query()->update(['value' => 'changed@example.com']);
    expect($service->execute($f['session'], httpCall(), new AiTurnBudget))->toBe($result);
    ContactCustomFieldValue::query()->update(['value' => 'ana@example.com']);
    expect($service->execute($f['session'], httpCall('another-call'), new AiTurnBudget))->toBe($result);
    Http::assertSentCount(1);
    expect(DB::table('ai_session_actions')->value('http_output'))->not->toContain('activate/one', 'ana@example.com');
    expect(DB::table('ai_http_secrets')->value('value'))->not->toContain('header-secret');
    expect(json_encode($f['flow']->fresh()->graph))->not->toContain('header-secret');
});

test('HTTP missing fields and unauthorized arguments do not dispatch', function () {
    $f = httpFixture(httpTool());
    $field = $f['workspace']->contactCustomFields()->create(['name' => 'Email', 'type' => 'text']);
    $graph = $f['version']->graph;
    $graph['nodes'][1]['data']['ai_tools'][0]['parameters'][] = ['key' => 'email', 'source' => 'field', 'field_id' => $field->id];
    $f['version']->update(['graph' => $graph]);
    Http::fake();
    $service = app(AiActionService::class);
    expect($service->execute($f['session'], httpCall(), new AiTurnBudget))->toMatchArray(['status' => 'error', 'reason' => 'missing_parameters', 'fields' => ['email']]);
    expect($service->execute($f['session'], httpCall('bad', ['nome' => 'Ana', 'curso_id' => '999']), new AiTurnBudget)['reason'])->toBe('invalid_arguments');
    Http::assertNothingSent();
});

test('HTTP timeout, interruption, pending reservation and expired recovery never retry mutations', function () {
    $f = httpFixture(httpTool());
    $attempts = 0;
    Http::fake(function () use (&$attempts) {
        $attempts++;
        throw new ConnectionException('timeout with sensitive content');
    });
    $service = app(AiActionService::class);
    $result = $service->execute($f['session'], httpCall(), new AiTurnBudget);
    expect($result['status'])->toBe('uncertain')->and(json_encode($result))->not->toContain('sensitive');
    expect($service->execute($f['session'], httpCall('duplicate'), new AiTurnBudget))->toBe($result);
    expect($attempts)->toBe(1);
    DB::table('ai_session_actions')->update(['http_output' => null]);
    expect($service->execute($f['session'], httpCall(), new AiTurnBudget))->toMatchArray(['status' => 'uncertain', 'reason' => 'already_attempted']);
    $f['session']->update(['status' => 'completed']);
    expect($service->execute($f['session'], httpCall('interrupted'), new AiTurnBudget)['status'])->toBe('denied');
    expect($attempts)->toBe(1);
});

test('HTTP GET uses query and HTTP limits are per turn', function () {
    $f = httpFixture(httpTool(['method' => 'GET']));
    Http::fake(['school.example/*' => Http::response('certificate unavailable', 404)]);
    $budget = new AiTurnBudget;
    for ($i = 0; $i < 5; $i++) {
        expect(app(AiActionService::class)->execute($f['session'], httpCall('get-'.$i), $budget))->toMatchArray(['status' => 'error', 'http_status' => 404]);
    }
    expect(app(AiActionService::class)->execute($f['session'], httpCall('get-limit'), $budget)['reason'])->toBe('http_call_limit');
    Http::assertSentCount(5);
    Http::assertSent(fn ($r) => $r->method() === 'GET' && str_contains($r->url(), 'curso_id=123') && $r->body() === '');
});

test('HTTP rejects oversized results and does not follow redirects', function () {
    $f = httpFixture(httpTool(['method' => 'GET']));
    Http::fake(['school.example/*' => Http::sequence()->push(str_repeat('x', 16385))->push('', 302, ['Location' => 'http://127.0.0.1'])]);
    expect(app(AiActionService::class)->execute($f['session'], httpCall(), new AiTurnBudget)['reason'])->toBe('response_too_large');
    expect(app(AiActionService::class)->execute($f['session'], httpCall('redirect'), new AiTurnBudget))->toMatchArray(['status' => 'error', 'http_status' => 302]);
    Http::assertSentCount(2);
});

test('HTTP secrets are immutable, scoped and stripped from exports and assistant context', function () {
    $f = httpFixture(httpTool(['headers' => [['key' => 'Authorization', 'value' => 'first-secret']]]));
    $config = app(AiHttpToolConfiguration::class);
    $oldGraph = $f['flow']->graph;
    $graph = $oldGraph;
    $graph['nodes'][1]['data']['ai_tools'][0]['headers'][0]['value'] = '';
    expect($config->protect($graph, $f['flow']))->toBe($oldGraph);
    $graph['nodes'][1]['data']['ai_tools'][0]['headers'][0]['value'] = 'second-secret';
    $newGraph = $config->protect($graph, $f['flow']);
    expect($newGraph)->not->toBe($oldGraph)->and(AiHttpSecret::count())->toBe(2);
    $document = app(FlowTransport::class)->export($f['flow'], 'published');
    expect(json_encode($document))->not->toContain('first-secret', 'secret_ref');
    $decoded = app(FlowTransport::class)->decode(json_encode($document));
    $imported = app(FlowTransport::class)->graph($decoded, $f['workspace']);
    expect(fn () => $config->validate($imported['nodes'][1]['data'], true, $f['flow']))->toThrow(ValidationException::class);
    expect(app(AssistantTools::class)->sanitize(['graph' => $oldGraph]))->not->toHaveKey('graph.nodes.1.data.ai_tools');
    $other = $f['workspace']->flows()->create(['name' => 'Other', 'graph' => $oldGraph]);
    expect(fn () => $config->protect($oldGraph, $other))->toThrow(ValidationException::class);
});

test('HTTP field references protect deletion and reject foreign workspace fields', function () {
    $f = httpFixture(httpTool());
    $field = $f['workspace']->contactCustomFields()->create(['name' => 'Email', 'type' => 'text']);
    $graph = $f['flow']->graph;
    $graph['nodes'][1]['data']['ai_tools'][0]['parameters'][] = ['key' => 'email', 'source' => 'field', 'field_id' => $field->id];
    $f['flow']->update(['graph' => $graph]);
    expect(app(ContactResourceReferences::class)->find($f['workspace'], 'field', $field->id))->not->toBeEmpty();
    $foreign = User::factory()->create()->fresh()->currentWorkspace->contactCustomFields()->create(['name' => 'Foreign', 'type' => 'text']);
    $graph['nodes'][1]['data']['ai_tools'][0]['parameters'][2]['field_id'] = $foreign->id;
    expect(fn () => app(AiHttpToolConfiguration::class)->protect($graph, $f['flow']))->toThrow(ValidationException::class);
});

test('HTTP tool validation rejects duplicate names IDs headers and source combinations', function () {
    $config = app(AiHttpToolConfiguration::class);
    expect(fn () => $config->validate(['ai_tools' => [httpTool(), httpTool()]]))->toThrow(ValidationException::class);
    foreach ([
        ['headers' => [['key' => 'Authorization'], ['key' => 'authorization']]],
        ['headers' => [['key' => 'Host']]], ['headers' => [['key' => "X-Test\r\nInjected"]]],
        ['parameters' => [['key' => 'x', 'source' => 'fixed', 'value' => '1', 'field_id' => 1]]],
        ['parameters' => [['key' => 'x', 'source' => 'ai', 'instruction' => 'X'], ['key' => 'x', 'source' => 'fixed', 'value' => '2']]],
        ['url' => 'http://example.com'], ['url' => 'https://user:pass@example.com'], ['url' => 'https://example.com?token=secret'],
    ] as $invalid) {
        expect(fn () => $config->validate(['ai_tools' => [httpTool($invalid)]]))->toThrow(ValidationException::class);
    }
});

test('HTTP destination rejects private reserved mapped and metadata IPs', function () {
    $destination = new AiHttpDestination;
    foreach (['127.0.0.1', '10.0.0.1', '172.16.0.1', '192.168.1.2', '169.254.169.254', '0.0.0.0', '100.100.100.200', '224.0.0.1', '::1', 'fc00::1', 'fe80::1', '::ffff:127.0.0.1', '2002:7f00:1::', '2001:db8::1'] as $ip) {
        expect($destination->publicIp($ip))->toBeFalse();
    }
    expect($destination->publicIp('93.184.216.34'))->toBeTrue()->and($destination->publicIp('2606:4700:4700::1111'))->toBeTrue();
    $mixed = Mockery::mock(AiHttpDestination::class)->makePartial();
    $mixed->shouldReceive('addresses')->andReturn(['93.184.216.34', '10.0.0.1']);
    expect(fn () => $mixed->resolve('https://school.example'))->toThrow(RuntimeException::class);
});

test('HTTP output returns through the same Responses conversation without ending the AI block', function () {
    config(['services.uazapi.base_url' => 'https://api.uazapi.test']);
    $f = httpFixture(httpTool());
    Http::fake([
        'school.example/*' => Http::response(['link' => 'https://school.example/activate/one']),
        'api.openai.com/v1/conversations' => Http::response(['id' => 'conv-http']),
        'api.openai.com/v1/responses' => Http::sequence()->push(['output' => [[
            'type' => 'function_call', 'call_id' => 'call-http', 'name' => httpCall()['name'], 'arguments' => '{"nome":"Ana"}',
        ]]])->push(['output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'Use seu link de ativação.']]]]]),
        'api.uazapi.test/*' => Http::response(['id' => 'out-http', 'status' => 'sent']),
    ]);
    app(AiSessionService::class)->process($f['session']->id, null);
    expect($f['session']->fresh()->status)->toBe('active')->and($f['session']->fresh()->remote_conversation_id)->toBe('conv-http');
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/responses') && ($r['input'][0]['type'] ?? '') === 'function_call_output'
        && $r['input'][0]['call_id'] === 'call-http' && (json_decode($r['input'][0]['output'], true)['data']['link'] ?? '') === 'https://school.example/activate/one');
    expect($f['execution']->fresh()->context)->not->toHaveKey('ai_pending_tool');
});

test('HTTP dispatch pins validated DNS and disables redirects proxies and TLS bypass', function () {
    $f = httpFixture(httpTool());
    $options = [];
    Http::fake(function ($request, $requestOptions) use (&$options) {
        $options = $requestOptions;

        return Http::response(['ok' => true]);
    });
    app(AiActionService::class)->execute($f['session'], httpCall(), new AiTurnBudget);
    expect($options['curl'][CURLOPT_RESOLVE])->toBe(['school.example:443:93.184.216.34'])
        ->and($options['allow_redirects'])->toBeFalse()->and($options['verify'])->toBeTrue()->and($options['proxy'])->toBe('')
        ->and($options['timeout'])->toBeLessThanOrEqual(10);
});

test('HTTP interruption before reservation prevents dispatch', function () {
    $f = httpFixture(httpTool());
    $destination = Mockery::mock(AiHttpDestination::class)->makePartial();
    $destination->shouldReceive('addresses')->andReturnUsing(function () use ($f) {
        $f['session']->update(['status' => 'completed']);

        return ['93.184.216.34'];
    });
    app()->instance(AiHttpDestination::class, $destination);
    Http::fake();
    expect(app(AiActionService::class)->execute($f['session'], httpCall(), new AiTurnBudget)['status'])->toBe('inactive');
    Http::assertNothingSent();
    expect(DB::table('ai_session_actions')->count())->toBe(0);
});
