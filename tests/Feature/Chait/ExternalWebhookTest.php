<?php

use App\Jobs\Chat\ProcessInboundEvent;
use App\Jobs\ExpireFlowWait;
use App\Jobs\ProcessFlowExecution;
use App\Jobs\ProcessFlowMenu;
use App\Models\Contact;
use App\Models\ContactChannel;
use App\Models\ContactCustomFieldValue;
use App\Models\ExternalWebhook;
use App\Models\ExternalWebhookEvent;
use App\Models\ExternalWebhookReceipt;
use App\Models\FlowExecution;
use App\Models\Thread;
use App\Models\UazapiConnection;
use App\Models\UazapiInbox;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Contacts\InternationalPhone;
use App\Services\ExternalWebhooks\PayloadFields;
use App\Services\ExternalWebhooks\WebhookFailure;
use App\Services\ExternalWebhooks\WebhookFlowStarter;
use App\Services\Flows\FlowAutomationControl;
use App\Services\Flows\FlowExecutionManager;
use App\Services\Flows\FlowInboundProcessor;
use App\Services\Flows\FlowMenuRuntime;
use App\Services\Flows\FlowMessageGrouping;
use App\Services\Flows\FlowRuntime;
use App\Services\Uazapi\UazapiClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

function externalFixture(): array
{
    $user = User::factory()->create();
    $workspace = $user->fresh()->currentWorkspace;
    $webhook = ExternalWebhook::create(['workspace_id' => $workspace->id, 'name' => 'Compras', 'endpoint_key' => bin2hex(random_bytes(32)), 'status' => 'test', 'mappings' => [], 'tag_rules' => [], 'payload_fields' => []]);

    return [$user, $workspace, $webhook, "/workspaces/{$workspace->id}/webhooks/{$webhook->id}"];
}

function externalMapping(string $target, array $path, string $kind = 'native'): array
{
    return ['source_path' => $path, 'target_kind' => $kind, 'target' => $kind === 'custom' ? (int) $target : $target];
}

function externalActivate(ExternalWebhook $webhook, array $mappings = [], array $rules = []): void
{
    $webhook->update(['status' => 'active', 'mappings' => [externalMapping('phone', ['phone']), ...$mappings], 'tag_rules' => $rules,
        'payload_fields' => [['path' => ['phone'], 'label' => 'phone', 'type' => 'string']]]);
}

function externalReceiveUrl(ExternalWebhook $webhook): string
{
    return route('webhooks.external.receive', $webhook->endpoint_key);
}

test('administrators create independent webhooks in test mode with opaque stable URLs', function () {
    [$user, $workspace, $webhook, $endpoint] = externalFixture();
    $this->actingAs($user)->postJson("/workspaces/{$workspace->id}/webhooks", ['name' => 'Formulário'])->assertCreated()->assertJsonPath('data.status', 'test');
    $second = ExternalWebhook::where('name', 'Formulário')->sole();
    expect(strlen($second->endpoint_key))->toBe(64)->and($second->endpoint_key)->not->toBe($webhook->endpoint_key);
    $this->putJson($endpoint, ['name' => 'Renomeado', 'status' => 'test', 'mappings' => [], 'tag_rules' => []])->assertOk();
    expect($webhook->fresh()->endpoint_key)->toBe($webhook->endpoint_key);
    $this->get("/workspaces/{$workspace->id}/webhooks")->assertInertia(fn (Assert $page) => $page->component('webhooks/index')->has('webhooks', 2));
    expect(DB::table('audit_logs')->where('action', 'like', 'external_webhook.%')->get()->toJson())->not->toContain($webhook->endpoint_key);
});

test('every administration endpoint requires admin permissions', function (string $role) {
    [$user, $workspace, $webhook, $endpoint] = externalFixture();
    $user->membershipFor($workspace)->update(['role' => $role, 'can_manage_flows' => true]);
    $this->actingAs($user->fresh());
    foreach ([['GET', "/workspaces/{$workspace->id}/webhooks"], ['POST', "/workspaces/{$workspace->id}/webhooks"], ['GET', $endpoint], ['PUT', $endpoint], ['GET', "$endpoint/snapshot"], ['POST', "$endpoint/sample"], ['DELETE', "$endpoint/sample"], ['POST', "$endpoint/capture"], ['POST', "$endpoint/simulate"]] as [$method, $url]) {
        $this->json($method, $url, [])->assertForbidden();
    }
})->with(['manager', 'agent']);

test('administration cannot read or change a webhook through another workspace', function () {
    [$user, $workspace, $webhook, $endpoint] = externalFixture();
    $other = Workspace::factory()->create();
    $this->actingAs($user)->getJson("/workspaces/{$other->id}/webhooks/{$webhook->id}/snapshot")->assertForbidden();
    $foreign = ExternalWebhook::create(['workspace_id' => $other->id, 'name' => 'Privado', 'endpoint_key' => bin2hex(random_bytes(32)), 'mappings' => [], 'tag_rules' => [], 'payload_fields' => []]);
    $this->getJson("/workspaces/{$workspace->id}/webhooks/{$foreign->id}/snapshot")->assertNotFound();
    $this->getJson("$endpoint/snapshot")->assertOk()->assertHeader('Cache-Control', 'no-store, private');
});

test('test requests only capture an encrypted example and its typed paths', function () {
    [, $workspace, $webhook] = externalFixture();
    $payload = ['phone' => '5527999999999', 'buyers' => [['a.b' => 'segredo', 'zero' => 0, 'flag' => false]], 'null' => null];
    $this->postJson(externalReceiveUrl($webhook), $payload)->assertOk()->assertJsonPath('status', 'received');
    expect(Contact::where('workspace_id', $workspace->id)->count())->toBe(0)
        ->and(DB::table('external_webhooks')->where('id', $webhook->id)->value('sample_payload'))->not->toContain('segredo')
        ->and($webhook->fresh()->sample_payload)->toContain('segredo');
    $fields = $webhook->fresh()->payload_fields;
    expect($fields[1]['path'])->toBe(['buyers', 0, 'a.b'])->and($fields[1]['label'])->toBe('buyers[0]["a.b"]');
    expect(DB::table('external_webhook_receipts')->get()->toJson())->not->toContain('segredo')->not->toContain('5527999999999');
});

test('paste capture polling and deleting a sample preserve the mapping and draft', function () {
    [$user, , $webhook, $endpoint] = externalFixture();
    $this->actingAs($user)->postJson("$endpoint/sample", ['payload' => '{"buyer":{"phone":"5527999999999"}}'])->assertOk();
    $mapping = [externalMapping('phone', ['buyer', 'phone'])];
    $this->putJson($endpoint, ['name' => 'Compras', 'status' => 'test', 'mappings' => $mapping, 'tag_rules' => []])->assertOk();
    $this->postJson("$endpoint/capture")->assertOk();
    expect($webhook->fresh()->capture_until->isFuture())->toBeTrue();
    $this->deleteJson("$endpoint/sample")->assertOk()->assertJsonPath('data.sample_payload', null);
    expect($webhook->fresh()->payload_fields)->not->toBeEmpty()->and($webhook->fresh()->mappings)->toBe($mapping);
});

test('activation requires a phone mapping valid sources compatible types and distinct destinations', function () {
    [$user, , $webhook, $endpoint] = externalFixture();
    $this->actingAs($user)->postJson("$endpoint/sample", ['payload' => '{"phone":"5527999999999","flag":true}'])->assertOk();
    $base = ['name' => 'Compras', 'status' => 'active', 'tag_rules' => []];
    $this->putJson($endpoint, [...$base, 'mappings' => []])->assertUnprocessable()->assertJsonValidationErrors('mappings');
    $this->putJson($endpoint, [...$base, 'mappings' => [externalMapping('phone', ['missing'])]])->assertUnprocessable()->assertJsonValidationErrors('mappings.0.source_path');
    $this->putJson($endpoint, [...$base, 'mappings' => [externalMapping('phone', ['flag'])]])->assertUnprocessable()->assertJsonValidationErrors('mappings.0.source_path');
    $this->putJson($endpoint, [...$base, 'mappings' => [externalMapping('phone', ['phone']), externalMapping('phone', ['phone'])]])->assertUnprocessable()->assertJsonValidationErrors('mappings.1.target');
    $this->putJson($endpoint, [...$base, 'mappings' => [externalMapping('phone', ['phone'])]])->assertOk();
    $this->putJson($endpoint, [...$base, 'mappings' => []])->assertUnprocessable();
    expect($webhook->fresh()->status)->toBe('active');
});

test('configuration rejects foreign fields tags and contradictory actions within a rule', function () {
    [$user, $workspace, , $endpoint] = externalFixture();
    $other = Workspace::factory()->create();
    $field = $other->contactCustomFields()->create(['name' => 'Privado', 'type' => 'text']);
    $tag = $other->tags()->create(['name' => 'Privada']);
    $localTag = $workspace->tags()->create(['name' => 'Cliente']);
    $this->actingAs($user);
    $base = ['name' => 'Compras', 'status' => 'test'];
    $this->putJson($endpoint, [...$base, 'mappings' => [externalMapping((string) $field->id, ['value'], 'custom')], 'tag_rules' => []])->assertUnprocessable();
    $this->putJson($endpoint, [...$base, 'mappings' => [], 'tag_rules' => [['condition' => null, 'add' => [$tag->id], 'remove' => []]]])->assertUnprocessable();
    $this->putJson($endpoint, [...$base, 'mappings' => [], 'tag_rules' => [['condition' => null, 'add' => [$localTag->id], 'remove' => [$localTag->id]]]])->assertUnprocessable();
});

test('upsert preserves absent null empty and invalid optional values but accepts zero and false', function () {
    [, $workspace, $webhook] = externalFixture();
    $field = $workspace->contactCustomFields()->create(['name' => 'Número', 'type' => 'text']);
    $flag = $workspace->contactCustomFields()->create(['name' => 'Flag', 'type' => 'text']);
    externalActivate($webhook, [externalMapping('display_name', ['name']), externalMapping('email', ['email']), externalMapping('cpf', ['cpf']), externalMapping((string) $field->id, ['zero'], 'custom'), externalMapping((string) $flag->id, ['flag'], 'custom')]);
    $url = externalReceiveUrl($webhook);
    $this->postJson($url, ['phone' => '+55 (27) 99999-9999', 'name' => 'Maria', 'email' => 'maria@example.com', 'cpf' => '123', 'zero' => 0, 'flag' => false])->assertOk()->assertJsonPath('status', 'processed');
    $contact = Contact::where('workspace_id', $workspace->id)->sole();
    expect($contact->phone)->toBe('5527999999999')->and($contact->customFieldValues()->pluck('value', 'field_id')->all())->toBe([$field->id => '0', $flag->id => 'false']);
    $this->postJson($url, ['phone' => '5527999999999', 'name' => '  ', 'email' => 'invalid', 'cpf' => null, 'zero' => []])->assertOk()->assertJsonPath('status', 'ignored')->assertJsonCount(2, 'warnings');
    expect($contact->fresh()->display_name)->toBe('Maria')->and($contact->fresh()->email)->toBe('maria@example.com')->and($contact->fresh()->cpf)->toBe('123')->and(Contact::where('workspace_id', $workspace->id)->count())->toBe(1);
});

test('phone failure prevents all CRM operations', function (mixed $phone) {
    [, $workspace, $webhook] = externalFixture();
    $tag = $workspace->tags()->create(['name' => 'Cliente']);
    externalActivate($webhook, [], [['condition' => null, 'add' => [$tag->id], 'remove' => []]]);
    $this->postJson(externalReceiveUrl($webhook), ['phone' => $phone])->assertUnprocessable()->assertJsonPath('code', 'invalid_phone');
    expect(Contact::where('workspace_id', $workspace->id)->count())->toBe(0)->and(DB::table('contact_tag')->count())->toBe(0)->and($webhook->receipts()->sole()->error_code)->toBe('invalid_phone');
})->with([null, '', '   ', '123', '5511999999999@s.whatsapp.net', '5511999999999 ext 2', false, [['number' => '5511999999999']]]);

test('international phone normalization accepts DDI forms and rejects local numbers', function () {
    $phones = new InternationalPhone;
    foreach (['+55 (27) 99999-9999', '005527999999999', '5527999999999', 5527999999999] as $value) {
        expect($phones->normalize($value))->toBe('5527999999999');
    }
    expect($phones->normalize('11999999999'))->toBeNull()->and($phones->normalize('+1 650 253 0000'))->toBe('16502530000');
});

test('ordered tag conditions compare JSON types and the current payload with last action winning', function () {
    [, $workspace, $webhook] = externalFixture();
    $tag = $workspace->tags()->create(['name' => 'Cliente']);
    $falseTag = $workspace->tags()->create(['name' => 'Outra']);
    externalActivate($webhook, [], [
        ['condition' => null, 'add' => [$tag->id], 'remove' => []],
        ['condition' => ['source_path' => ['status'], 'value' => 'approved'], 'add' => [], 'remove' => [$tag->id]],
        ['condition' => ['source_path' => ['number'], 'value' => '0'], 'add' => [$falseTag->id], 'remove' => []],
    ]);
    $url = externalReceiveUrl($webhook);
    $this->postJson($url, ['phone' => '5527999999999', 'status' => 'approved', 'number' => 0])->assertOk();
    $contact = Contact::where('workspace_id', $workspace->id)->sole();
    expect($contact->tags()->count())->toBe(0);
    $this->postJson($url, ['phone' => '5527999999999', 'status' => 'Approved'])->assertOk();
    expect($contact->tags()->pluck('tags.id')->all())->toBe([$tag->id]);
    $this->postJson($url, ['phone' => '5527999999999'])->assertOk()->assertJsonPath('status', 'ignored');
    expect($contact->tags()->count())->toBe(1);
});

test('multiple webhooks share a contact while workspaces remain isolated and repeats run again', function () {
    [, $workspace, $webhook] = externalFixture();
    [, $other, $foreign] = externalFixture();
    $second = $webhook->replicate(['endpoint_key']);
    $second->endpoint_key = bin2hex(random_bytes(32));
    $second->save();
    foreach ([$webhook, $second, $foreign] as $target) {
        externalActivate($target, [externalMapping('display_name', ['name'])]);
    }
    foreach ([[$webhook, 'Primeiro'], [$second, 'Segundo'], [$foreign, 'Isolado'], [$second, 'Repetido']] as [$target, $name]) {
        $this->postJson(externalReceiveUrl($target), ['phone' => '5527999999999', 'name' => $name, 'workspace_id' => $other->id])->assertOk();
    }
    expect(Contact::where('workspace_id', $workspace->id)->sole()->display_name)->toBe('Repetido')->and(Contact::where('workspace_id', $other->id)->sole()->display_name)->toBe('Isolado')->and($second->receipts()->count())->toBe(2);
    foreach (['threads', 'flow_executions', 'sequence_enrollments', 'messages'] as $table) {
        expect(DB::table($table)->count())->toBe(0);
    }
});

test('simulation uses the unsaved configuration even when active without changing CRM or activation', function () {
    [$user, $workspace, $webhook, $endpoint] = externalFixture();
    $tag = $workspace->tags()->create(['name' => 'Cliente']);
    externalActivate($webhook);
    $this->actingAs($user)->postJson("$endpoint/simulate", ['name' => 'Não salvo', 'status' => 'test', 'mappings' => [externalMapping('phone', ['buyer', 0, 'phone']), externalMapping('display_name', ['name'])], 'tag_rules' => [['condition' => null, 'add' => [$tag->id], 'remove' => []]], 'payload' => '{"buyer":[{"phone":"5527999999999"}],"name":"Maria"}'])->assertOk()->assertJsonPath('data.status', 'simulated');
    expect(Contact::where('workspace_id', $workspace->id)->count())->toBe(0)->and(DB::table('contact_tag')->count())->toBe(0)->and($webhook->fresh()->name)->toBe('Compras')->and($webhook->fresh()->status)->toBe('active')->and($webhook->receipts()->sole()->status)->toBe('simulated');
});

test('active payloads are only retained during an explicitly armed capture', function () {
    [$user, , $webhook, $endpoint] = externalFixture();
    externalActivate($webhook);
    $url = externalReceiveUrl($webhook);
    $this->postJson($url, ['phone' => '5527999999999'])->assertOk();
    expect($webhook->fresh()->sample_payload)->toBeNull();
    $this->actingAs($user)->postJson("$endpoint/capture")->assertOk();
    $this->postJson($url, ['phone' => '5527999999999', 'version' => 1])->assertOk();
    $captured = $webhook->fresh()->sample_payload;
    expect($captured)->toContain('version')->and($webhook->fresh()->capture_until)->toBeNull();
    $this->postJson($url, ['phone' => '5527999999999', 'version' => 2])->assertOk();
    expect($webhook->fresh()->sample_payload)->toBe($captured);
    $webhook->update(['capture_until' => now()->subMinute()]);
    $this->postJson($url, ['phone' => '5527999999999', 'version' => 3])->assertOk();
    expect($webhook->fresh()->sample_payload)->toBe($captured);
});

test('HTTP validation returns explicit statuses without mutating contacts', function () {
    [, , $webhook] = externalFixture();
    $url = externalReceiveUrl($webhook);
    $this->post($url, ['phone' => '5527999999999'])->assertStatus(415);
    $this->call('POST', $url, [], [], [], ['CONTENT_TYPE' => 'application/json'], '{oops')->assertStatus(400);
    foreach (['[]', '1', 'null', '{}'] as $raw) {
        $this->call('POST', $url, [], [], [], ['CONTENT_TYPE' => 'application/json'], $raw)->assertStatus(422);
    }
    config(['external-webhooks.max_body_bytes' => 10]);
    $this->postJson($url, ['phone' => '5527999999999'])->assertStatus(413);
    $this->postJson('/webhooks/'.str_repeat('a', 64), ['phone' => '5527999999999'])->assertNotFound();
    expect(Contact::count())->toBe(0);
});

test('payload limits and dotted property names are handled without confusing paths', function () {
    $fields = new PayloadFields;
    $payload = $fields->parse('{"a.b":"literal","a":{"b":"nested"},"list":[{"0":"property"}]}');
    expect($fields->resolve($payload, ['a.b']))->toBe('literal')->and($fields->resolve($payload, ['a', 'b']))->toBe('nested')->and($fields->resolve($payload, ['list', 0, '0']))->toBe('property')->and($fields->resolve($payload, ['list', '0', '0']))->toBeNull();
    config(['external-webhooks.max_fields' => 1]);
    expect(fn () => $fields->parse('{"a":1,"b":2}'))->toThrow(WebhookFailure::class);
    config(['external-webhooks.max_depth' => 2]);
    expect(fn () => $fields->parse('{"a":{"b":{"c":1}}}'))->toThrow(WebhookFailure::class);
});

test('rate limits use the resolved webhook and include retry information', function () {
    [, , $webhook] = externalFixture();
    config(['external-webhooks.requests_per_minute' => 1]);
    $this->postJson(externalReceiveUrl($webhook), ['phone' => '5527999999999'])->assertOk();
    $this->postJson(externalReceiveUrl($webhook), ['phone' => '5527999999999'])->assertStatus(429)->assertHeader('Retry-After');
});

test('CRM writes roll back on failure and the receipt records only a safe error', function () {
    [, $workspace, $webhook] = externalFixture();
    $field = $workspace->contactCustomFields()->create(['name' => 'Falha', 'type' => 'text']);
    externalActivate($webhook, [externalMapping((string) $field->id, ['value'], 'custom')]);
    ContactCustomFieldValue::saving(fn () => throw new RuntimeException('PII must not leak'));
    try {
        $response = $this->postJson(externalReceiveUrl($webhook), ['phone' => '5527999999999', 'value' => 'segredo'])->assertStatus(500)->assertJsonPath('code', 'internal_error');
        expect($response->getContent())->not->toContain('PII')->and(Contact::count())->toBe(0)->and(ContactCustomFieldValue::count())->toBe(0)->and($webhook->receipts()->sole()->status)->toBe('error');
    } finally {
        ContactCustomFieldValue::flushEventListeners();
    }
});

test('the UAZAPI reuses a contact created by an external webhook and preserves its data', function () {
    Queue::fake();
    [, $workspace, $webhook] = externalFixture();
    externalActivate($webhook, [externalMapping('display_name', ['name'])]);
    $this->postJson(externalReceiveUrl($webhook), ['phone' => '5527999999999', 'name' => 'CRM'])->assertOk();
    $contact = Contact::sole();
    $connection = UazapiConnection::factory()->create(['workspace_id' => $workspace->id, 'activated_at' => now()->subMinute()]);
    $secret = hash_hmac('sha256', 'uazapi-webhook:'.$connection->id, (string) config('app.key'));
    $connection->update(['webhook_secret_hash' => hash('sha256', $secret)]);
    $this->postJson(route('webhooks.uazapi', [$connection, $secret]), ['EventType' => 'messages', 'id' => 'shared-contact', 'message' => ['id' => 'message-shared', 'chatid' => '5527999999999@s.whatsapp.net', 'fromMe' => false, 'messageTimestamp' => now()->timestamp * 1000], 'chat' => ['wa_chatid' => '5527999999999@s.whatsapp.net', 'name' => 'WhatsApp']])->assertOk();
    app()->call([new ProcessInboundEvent(UazapiInbox::sole()->id), 'handle']);
    expect(Contact::count())->toBe(1)->and(ContactChannel::sole()->contact_id)->toBe($contact->id)->and(Thread::sole()->contact_id)->toBe($contact->id)->and($contact->fresh()->display_name)->toBe('CRM');
    $this->postJson(route('webhooks.uazapi', [$connection, $secret]), ['EventType' => 'messages', 'id' => 'lid-event', 'message' => ['id' => 'lid-message', 'chatid' => '123456789012345@lid', 'fromMe' => true, 'messageTimestamp' => now()->timestamp * 1000]])->assertOk();
    app()->call([new ProcessInboundEvent(UazapiInbox::latest('id')->first()->id), 'handle']);
    expect(Contact::count())->toBe(1);
});

test('receipt pruning retains recent metadata and the encrypted example', function () {
    [, $workspace, $webhook] = externalFixture();
    $webhook->update(['sample_payload' => '{"example":"retained"}']);
    foreach ([31, 1] as $days) {
        ExternalWebhookReceipt::create(['workspace_id' => $workspace->id, 'external_webhook_id' => $webhook->id, 'status' => 'received', 'created_at' => now()->subDays($days)]);
    }
    $this->artisan('webhooks:prune-receipts')->assertSuccessful();
    expect($webhook->receipts()->count())->toBe(1)->and($webhook->fresh()->sample_payload)->toContain('retained');
});

test('an armed active capture retains a rejected event for inspection', function () {
    [$user, , $webhook, $endpoint] = externalFixture();
    externalActivate($webhook);
    $this->actingAs($user)->postJson("$endpoint/capture")->assertOk();
    $this->postJson(externalReceiveUrl($webhook), ['phone' => 'invalid', 'debug' => 'inspect'])->assertUnprocessable();
    expect($webhook->fresh()->sample_payload)->toContain('inspect')->and($webhook->fresh()->capture_until)->toBeNull()->and(Contact::count())->toBe(0);
});

test('malformed conditions and destinations produce validation errors', function () {
    [$user, , , $endpoint] = externalFixture();
    $this->actingAs($user)->putJson($endpoint, ['name' => 'Webhook', 'status' => 'test', 'mappings' => [externalMapping('phone', ['phone'])], 'tag_rules' => [['condition' => [], 'add' => [], 'remove' => []]]])->assertUnprocessable();
    $this->putJson($endpoint, ['name' => 'Webhook', 'status' => 'test', 'mappings' => [['source_path' => ['phone'], 'target_kind' => 'native', 'target' => ['phone']]], 'tag_rules' => []])->assertUnprocessable();
});

test('the migration canonicalizes existing phones before adding the unique index', function () {
    [, $workspace] = externalFixture();
    (require database_path('migrations/2026_12_11_000001_create_external_webhook_events.php'))->down();
    $migration = require database_path('migrations/2026_10_14_000003_create_external_webhooks.php');
    $migration->down();
    $id = DB::table('contacts')->insertGetId(['workspace_id' => $workspace->id, 'phone' => '+55 (27) 99999-9999', 'display_name' => 'Keep me', 'created_at' => now(), 'updated_at' => now()]);
    $migration->up();
    expect(DB::table('contacts')->where('id', $id)->value('phone'))->toBe('5527999999999')->and(DB::table('contacts')->where('id', $id)->value('display_name'))->toBe('Keep me');
    expect(DB::table('contacts')->insertOrIgnore(['workspace_id' => $workspace->id, 'phone' => '5527999999999']))->toBe(0);
});

test('the migration detects canonical collisions without modifying or merging contacts', function () {
    [, $workspace] = externalFixture();
    (require database_path('migrations/2026_12_11_000001_create_external_webhook_events.php'))->down();
    $migration = require database_path('migrations/2026_10_14_000003_create_external_webhooks.php');
    $migration->down();
    foreach (['+55 (27) 99999-9999', '5527999999999'] as $phone) {
        DB::table('contacts')->insert(['workspace_id' => $workspace->id, 'phone' => $phone]);
    }
    expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Contact phone collision');
    expect(DB::table('contacts')->where('workspace_id', $workspace->id)->pluck('phone')->all())->toBe(['+55 (27) 99999-9999', '5527999999999']);
});

test('configuration preserves whitespace in JSON keys and exact equality values', function () {
    [$user, $workspace, $webhook, $endpoint] = externalFixture();
    $tag = $workspace->tags()->create(['name' => 'Exact match']);
    $this->actingAs($user)->postJson("$endpoint/sample", ['payload' => '{" phone ":"5527999999999"," status ":" approved ","empty":""}'])->assertOk();
    $rules = [
        ['condition' => ['source_path' => [' status '], 'value' => ' approved '], 'add' => [$tag->id], 'remove' => []],
        ['condition' => ['source_path' => ['empty'], 'value' => ''], 'add' => [$tag->id], 'remove' => []],
    ];
    $this->putJson($endpoint, ['name' => '  Exact  ', 'status' => 'active', 'mappings' => [externalMapping('phone', [' phone '])], 'tag_rules' => $rules])->assertOk();
    expect($webhook->fresh()->name)->toBe('Exact')->and($webhook->fresh()->tag_rules)->toBe($rules);
    $this->postJson(externalReceiveUrl($webhook), [' phone ' => '5527999999999', ' status ' => ' approved '])->assertOk();
    expect(Contact::where('workspace_id', $workspace->id)->sole()->tags()->count())->toBe(1);
});

test('settings webhooks lists only the current workspace for administrators', function (string $role) {
    [$user, $workspace, $webhook] = externalFixture();
    $user->membershipFor($workspace)->update(['role' => $role]);
    [, , $foreign] = externalFixture();
    $foreign->update(['name' => 'Outro workspace']);
    $this->actingAs($user->fresh())->get('/settings/webhooks')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('webhooks/index')->where('workspace.id', $workspace->id)->has('webhooks', 1)->where('webhooks.0.id', $webhook->id));
})->with(['owner', 'admin']);

test('settings webhooks requires authentication and administrative access', function () {
    $this->get('/settings/webhooks')->assertRedirect(route('login'));
    [$user, $workspace] = externalFixture();
    foreach (['manager', 'agent'] as $role) {
        $user->membershipFor($workspace)->update(['role' => $role]);
        $this->actingAs($user->fresh())->get('/settings/webhooks')->assertForbidden();
    }
});

function webhookPublishedFlow(Workspace $workspace, string $name = 'Boas-vindas'): array
{
    $graph = ['nodes' => [['id' => 'start', 'type' => 'start', 'data' => []]], 'edges' => []];
    $flow = $workspace->flows()->create(['name' => $name, 'graph' => $graph]);
    $version = $flow->versions()->create(['workspace_id' => $workspace->id, 'version' => 1, 'graph' => $graph, 'published_at' => now()]);
    $flow->update(['is_active' => true, 'published_version_id' => $version->id]);

    return [$flow, $version];
}

test('webhook starts the first matching flow after applying tags and simulates without effects', function () {
    Queue::fake();
    [$user, $workspace, $webhook, $endpoint] = externalFixture();
    UazapiConnection::factory()->create(['workspace_id' => $workspace->id]);
    [$first] = webhookPublishedFlow($workspace);
    [$second] = webhookPublishedFlow($workspace, 'Outro');
    $tag = $workspace->tags()->create(['name' => 'Cliente']);
    $rules = [
        ['condition' => ['source_path' => ['state'], 'value' => 'no'], 'add' => [], 'remove' => [], 'flow_id' => $second->id],
        ['condition' => null, 'add' => [$tag->id], 'remove' => [], 'flow_id' => $first->id],
        ['condition' => null, 'add' => [], 'remove' => [], 'flow_id' => $second->id],
    ];
    $this->actingAs($user)->postJson("$endpoint/simulate", ['name' => 'Compras', 'mappings' => [externalMapping('phone', ['phone'])], 'tag_rules' => $rules, 'payload' => '{"phone":"5527999999999","state":"yes"}'])
        ->assertOk()->assertJsonPath('data.flow_id', $first->id)->assertJsonPath('data.matched_rules', [1, 2]);
    expect(Contact::where('workspace_id', $workspace->id)->count())->toBe(0)->and(FlowExecution::count())->toBe(0);
    externalActivate($webhook, [], $rules);
    $this->postJson(externalReceiveUrl($webhook), ['phone' => '5527999999999', 'state' => 'yes'])->assertOk();
    $execution = FlowExecution::sole();
    expect($execution->flow_id)->toBe($first->id)->and($execution->trigger_source)->toBe('webhook')
        ->and($execution->contact->tags()->pluck('tags.id')->all())->toBe([$tag->id])
        ->and($webhook->receipts()->latest('id')->first()->flow_result['status'])->toBe('started');
    Queue::assertPushed(ProcessFlowExecution::class, fn ($job) => $job->afterCommit === true);
});

test('webhook replaces an active execution but preserves it when automation is blocked', function (string $blocker) {
    Queue::fake();
    [, $workspace, $webhook] = externalFixture();
    $connection = UazapiConnection::factory()->create(['workspace_id' => $workspace->id]);
    [$flow, $version] = webhookPublishedFlow($workspace);
    $contact = Contact::factory()->create(['workspace_id' => $workspace->id, 'phone' => '5527999999999']);
    $thread = Thread::factory()->create(['workspace_id' => $workspace->id, 'uazapi_connection_id' => $connection->id, 'contact_id' => $contact->id, 'status' => 'bot', 'human_opened_at' => null]);
    $old = app(FlowRuntime::class)->start($version, $contact->id, $thread->id, $connection, 'test');
    if ($blocker === 'paused') {
        DB::table('automation_pauses')->insert(['workspace_id' => $workspace->id, 'uazapi_connection_id' => $connection->id, 'contact_id' => $contact->id, 'reason' => 'manual', 'created_at' => now(), 'updated_at' => now()]);
    } elseif ($blocker === 'human') {
        $thread->update(['status' => 'open', 'human_opened_at' => now()]);
    }
    externalActivate($webhook, [], [['condition' => null, 'add' => [], 'remove' => [], 'flow_id' => $flow->id]]);
    $this->postJson(externalReceiveUrl($webhook), ['phone' => $contact->phone])->assertOk();
    expect($old->fresh()->status)->toBe($blocker === 'none' ? 'interrupted' : 'running')
        ->and($webhook->receipts()->sole()->flow_result['status'])->toBe($blocker === 'none' ? 'started' : $blocker)
        ->and(FlowExecution::count())->toBe($blocker === 'none' ? 2 : 1);
})->with(['none', 'paused', 'human']);

test('flow rules validate workspace and availability and protect active webhook references', function () {
    [$user, $workspace, $webhook, $endpoint] = externalFixture();
    [$flow] = webhookPublishedFlow($workspace);
    [$foreign] = webhookPublishedFlow(Workspace::factory()->create());
    $base = ['name' => 'Compras', 'status' => 'test', 'mappings' => [], 'tag_rules' => [['condition' => null, 'add' => [], 'remove' => [], 'flow_id' => $foreign->id]]];
    $this->actingAs($user)->putJson($endpoint, $base)->assertUnprocessable()->assertJsonValidationErrors('tag_rules.0.flow_id');
    $base['tag_rules'][0]['flow_id'] = $flow->id;
    $this->putJson($endpoint, $base)->assertOk();
    externalActivate($webhook, [], $base['tag_rules']);
    $this->postJson(externalReceiveUrl($webhook), ['phone' => '5527999999999'])->assertOk();
    expect($webhook->receipts()->sole()->flow_result['status'])->toBe('connection_unavailable');
    $this->postJson(route('workspaces.flows.deactivate', [$workspace, $flow]))->assertOk();
});

test('webhook test mode has no flow effects and unavailable flows preserve contact updates', function () {
    Queue::fake();
    [, $workspace, $webhook] = externalFixture();
    UazapiConnection::factory()->create(['workspace_id' => $workspace->id]);
    [$flow] = webhookPublishedFlow($workspace);
    externalActivate($webhook, [], [['condition' => null, 'add' => [], 'remove' => [], 'flow_id' => $flow->id]]);
    $webhook->update(['status' => 'test']);
    $this->postJson(externalReceiveUrl($webhook), ['phone' => '5527999999999'])->assertOk()->assertJsonPath('status', 'received');
    expect(Contact::where('workspace_id', $workspace->id)->count())->toBe(0)->and(FlowExecution::count())->toBe(0);
    $webhook->update(['status' => 'active']);
    $flow->update(['is_active' => false]);
    $this->postJson(externalReceiveUrl($webhook), ['phone' => '5527999999999'])->assertOk();
    expect(Contact::where('workspace_id', $workspace->id)->count())->toBe(1)
        ->and($webhook->receipts()->latest('id')->first()->flow_result['status'])->toBe('flow_unavailable')
        ->and(FlowExecution::count())->toBe(0);
});

test('completed events preserve CRM tags and the active execution on retry', function () {
    Queue::fake();
    [, $workspace, $webhook] = externalFixture();
    UazapiConnection::factory()->create(['workspace_id' => $workspace->id]);
    [$flow] = webhookPublishedFlow($workspace);
    $tag = $workspace->tags()->create(['name' => 'Compra']);
    externalActivate($webhook, [externalMapping('display_name', ['name'])], [
        ['condition' => null, 'add' => [$tag->id], 'remove' => [], 'flow_id' => $flow->id],
    ]);
    $payload = ['event_id' => 'purchase-1', 'phone' => '5527999999999', 'name' => 'Cliente'];
    $original = $this->postJson(externalReceiveUrl($webhook), $payload)->assertOk()->assertJsonPath('duplicate', false)->json('receipt_id');
    $execution = FlowExecution::sole();
    $contact = Contact::sole();
    $contact->update(['display_name' => 'Alterado depois']);
    $contact->tags()->detach();
    $this->postJson(externalReceiveUrl($webhook), array_reverse($payload, true))->assertOk()
        ->assertJsonPath('status', 'processed')->assertJsonPath('duplicate', true)->assertJsonPath('original_receipt_id', $original);
    expect($contact->fresh()->display_name)->toBe('Alterado depois')->and($contact->tags()->count())->toBe(0)
        ->and(FlowExecution::count())->toBe(1)->and($execution->fresh()->status)->toBe('running')
        ->and($webhook->receipts()->latest('id')->first()->duplicate)->toBeTrue();
    Queue::assertPushed(ProcessFlowExecution::class, 1);
});

test('event conflicts reject changed content without new effects', function () {
    [, , $webhook] = externalFixture();
    externalActivate($webhook, [externalMapping('display_name', ['name'])]);
    $payload = ['event_id' => 'sale', 'phone' => '5527999999999', 'name' => 'Original'];
    $this->postJson(externalReceiveUrl($webhook), $payload)->assertOk();
    $this->postJson(externalReceiveUrl($webhook), [...$payload, 'name' => 'Outro'])->assertStatus(409)->assertJsonPath('code', 'event_conflict');
    expect(Contact::sole()->display_name)->toBe('Original')->and(ExternalWebhookEvent::count())->toBe(1);
});

test('different event IDs and missing IDs continue to process the same contact', function () {
    Queue::fake();
    [, $workspace, $webhook] = externalFixture();
    UazapiConnection::factory()->create(['workspace_id' => $workspace->id]);
    [$flow] = webhookPublishedFlow($workspace);
    externalActivate($webhook, [], [['condition' => null, 'add' => [], 'remove' => [], 'flow_id' => $flow->id]]);
    foreach ([['event_id' => 'first'], ['event_id' => 'second'], [], []] as $extra) {
        $this->postJson(externalReceiveUrl($webhook), ['phone' => '5527999999999', ...$extra])->assertOk()->assertJsonPath('duplicate', false);
    }
    expect(Contact::count())->toBe(1)->and(FlowExecution::count())->toBe(4)->and(ExternalWebhookEvent::count())->toBe(2);
});

test('event identities are isolated by integration and workspace', function () {
    [, , $first] = externalFixture();
    [, , $foreign] = externalFixture();
    $second = $first->replicate(['endpoint_key']);
    $second->endpoint_key = bin2hex(random_bytes(32));
    $second->save();
    foreach ([$first, $second, $foreign] as $webhook) {
        externalActivate($webhook);
        $this->postJson(externalReceiveUrl($webhook), ['event_id' => 'same', 'phone' => '5527999999999'])->assertOk()->assertJsonPath('duplicate', false);
    }
    expect(ExternalWebhookEvent::count())->toBe(3)->and(Contact::count())->toBe(2);
});

test('a rolled back event can retry successfully without partial effects', function () {
    [, $workspace, $webhook] = externalFixture();
    externalActivate($webhook, [], [['condition' => null, 'add' => [], 'remove' => [], 'flow_id' => webhookPublishedFlow($workspace)[0]->id]]);
    $this->mock(WebhookFlowStarter::class)->shouldReceive('start')->once()->andThrow(new RuntimeException('private content'));
    $payload = ['event_id' => 'retry', 'phone' => '5527999999999'];
    $this->postJson(externalReceiveUrl($webhook), $payload)->assertStatus(500);
    expect(Contact::count())->toBe(0)->and(ExternalWebhookEvent::count())->toBe(0);
    app()->forgetInstance(WebhookFlowStarter::class);
    $this->postJson(externalReceiveUrl($webhook), $payload)->assertOk()->assertJsonPath('duplicate', false);
    expect(Contact::count())->toBe(1)->and(ExternalWebhookEvent::count())->toBe(1);
});

test('failure after flow creation rolls back the event and permits one execution on retry', function () {
    Queue::fake();
    [, $workspace, $webhook] = externalFixture();
    UazapiConnection::factory()->create(['workspace_id' => $workspace->id]);
    [$flow] = webhookPublishedFlow($workspace);
    externalActivate($webhook, [], [['condition' => null, 'add' => [], 'remove' => [], 'flow_id' => $flow->id]]);
    ExternalWebhookReceipt::updating(function ($receipt) {
        if ($receipt->status === 'processed') {
            throw new RuntimeException('Failure before commit');
        }
    });
    $payload = ['event_id' => 'rollback-flow', 'phone' => '5527999999999'];
    try {
        $this->postJson(externalReceiveUrl($webhook), $payload)->assertStatus(500);
        expect(Contact::count())->toBe(0)->and(FlowExecution::count())->toBe(0)->and(ExternalWebhookEvent::count())->toBe(0);
    } finally {
        ExternalWebhookReceipt::flushEventListeners();
    }
    $this->postJson(externalReceiveUrl($webhook), $payload)->assertOk()->assertJsonPath('duplicate', false);
    $this->postJson(externalReceiveUrl($webhook), $payload)->assertOk()->assertJsonPath('duplicate', true);
    expect(FlowExecution::count())->toBe(1)->and(ExternalWebhookEvent::count())->toBe(1);
});

test('invalid explicit event IDs cannot silently bypass deduplication', function (mixed $id) {
    [, , $webhook] = externalFixture();
    externalActivate($webhook);
    $this->postJson(externalReceiveUrl($webhook), ['event_id' => $id, 'phone' => '5527999999999'])->assertUnprocessable()->assertJsonPath('code', 'invalid_event_id');
    expect(Contact::count())->toBe(0)->and(ExternalWebhookEvent::count())->toBe(0);
})->with([null, '', '   ', 123, false, [['id' => 'nested']], str_repeat('x', 256)]);

test('test captures do not consume an event ID before activation', function () {
    [, , $webhook] = externalFixture();
    $payload = ['event_id' => 'test-then-live', 'phone' => '5527999999999'];
    $this->postJson(externalReceiveUrl($webhook), $payload)->assertOk()->assertJsonPath('duplicate', false);
    expect(ExternalWebhookEvent::count())->toBe(0);
    externalActivate($webhook);
    $this->postJson(externalReceiveUrl($webhook), $payload)->assertOk()->assertJsonPath('duplicate', false);
    expect(Contact::count())->toBe(1);
});

test('event pruning has an independent retention window and stores no raw IDs or payloads', function () {
    [, , $webhook] = externalFixture();
    externalActivate($webhook);
    $payload = ['event_id' => 'secret-event-key', 'phone' => '5527999999999'];
    $original = $this->postJson(externalReceiveUrl($webhook), $payload)->assertOk()->json('receipt_id');
    $stored = DB::table('external_webhook_events')->get()->toJson();
    expect($stored)->not->toContain('secret-event-key')->not->toContain('5527999999999');
    $this->travel(31)->days();
    $this->artisan('webhooks:prune-receipts')->assertSuccessful();
    expect($webhook->receipts()->count())->toBe(0);
    $this->postJson(externalReceiveUrl($webhook), $payload)->assertOk()->assertJsonPath('duplicate', true)->assertJsonPath('original_receipt_id', $original);
    $this->artisan('webhooks:prune-events')->assertSuccessful();
    expect(ExternalWebhookEvent::count())->toBe(1);
    $this->travel(60)->days();
    $this->artisan('webhooks:prune-events')->assertSuccessful();
    expect(ExternalWebhookEvent::count())->toBe(0);
    $this->postJson(externalReceiveUrl($webhook), $payload)->assertOk()->assertJsonPath('duplicate', false);
});

test('webhook recovery dispatches the existing execution without restarting CRM or flows', function () {
    Queue::fake();
    [, $workspace, $webhook] = externalFixture();
    UazapiConnection::factory()->create(['workspace_id' => $workspace->id]);
    [$flow] = webhookPublishedFlow($workspace);
    externalActivate($webhook, [], [['condition' => null, 'add' => [], 'remove' => [], 'flow_id' => $flow->id]]);
    $this->postJson(externalReceiveUrl($webhook), ['event_id' => 'recover', 'phone' => '5527999999999'])->assertOk();
    $execution = FlowExecution::sole();
    Queue::fake();
    $this->travel(2)->minutes();
    $this->artisan('webhooks:recover-flows')->assertSuccessful();
    Queue::assertPushed(ProcessFlowExecution::class, fn ($job) => $job->executionId === $execution->id);
    expect(FlowExecution::count())->toBe(1)->and(ExternalWebhookEvent::count())->toBe(1);
    DB::table('flow_events')->insert(['workspace_id' => $workspace->id, 'flow_execution_id' => $execution->id, 'event_type' => 'transition', 'created_at' => now(), 'updated_at' => now()]);
    Queue::fake();
    $this->artisan('webhooks:recover-flows')->assertSuccessful();
    Queue::assertNothingPushed();
});

function humanWebhookFixture(string $status = 'open', bool $allow = true): array
{
    Queue::fake();
    [$user, $workspace, $webhook, $endpoint] = externalFixture();
    $connection = UazapiConnection::factory()->create(['workspace_id' => $workspace->id]);
    [$flow, $version] = webhookPublishedFlow($workspace);
    $contact = Contact::factory()->create(['workspace_id' => $workspace->id, 'phone' => '5527999999999']);
    $thread = Thread::factory()->create(['workspace_id' => $workspace->id, 'uazapi_connection_id' => $connection->id,
        'contact_id' => $contact->id, 'status' => $status, 'human_opened_at' => in_array($status, ['open', 'in_progress']) ? now() : null,
        'assigned_to_user_id' => $user->id]);
    externalActivate($webhook, [], [['condition' => null, 'add' => [], 'remove' => [], 'flow_id' => $flow->id]]);
    $webhook->update(['allow_during_human_service' => $allow]);

    return compact('user', 'workspace', 'webhook', 'endpoint', 'connection', 'flow', 'version', 'contact', 'thread');
}

test('human service permission defaults to false and is saved independently per webhook', function () {
    [$user, , $webhook, $endpoint] = externalFixture();
    [, , $other] = externalFixture();
    expect($webhook->fresh()->allow_during_human_service)->toBeFalse();
    $base = ['name' => 'Compras', 'status' => 'test', 'mappings' => [], 'tag_rules' => []];
    $this->actingAs($user)->putJson($endpoint, $base + ['allow_during_human_service' => true])
        ->assertOk()->assertJsonPath('data.allow_during_human_service', true);
    expect($other->fresh()->allow_during_human_service)->toBeFalse();
    $this->putJson($endpoint, $base + ['allow_during_human_service' => 'invalid'])->assertUnprocessable();
    $this->putJson($endpoint, $base + ['allow_during_human_service' => false])
        ->assertOk()->assertJsonPath('data.allow_during_human_service', false);
});

test('webhook authorization respects the attendance matrix and preserves global state', function (string $status, bool $allow) {
    extract(humanWebhookFixture($status, $allow));
    $before = $thread->fresh()->getAttributes();
    if (in_array($status, ['open', 'in_progress'])) {
        app(FlowAutomationControl::class)->humanOpened($thread);
    }
    $pauses = DB::table('automation_pauses')->get()->toJson();
    $this->postJson(externalReceiveUrl($webhook), ['phone' => $contact->phone, 'event_id' => 'payment-1'])->assertOk();
    $blocked = ! $allow && in_array($status, ['open', 'in_progress']);
    expect(FlowExecution::count())->toBe($blocked ? 0 : 1)
        ->and($webhook->receipts()->sole()->flow_result['status'])->toBe($blocked ? 'human' : 'started');
    if (! $blocked) {
        $execution = FlowExecution::sole();
        expect($execution->context['external_webhook_id'])->toBe($webhook->id)
            ->and(app(FlowRuntime::class)->canSend($execution))->toBeTrue();
        app(FlowRuntime::class)->run($execution->id);
        expect($execution->fresh()->status)->toBe('completed');
    }
    expect($thread->fresh()->getAttributes())->toBe($before)
        ->and(DB::table('automation_pauses')->get()->toJson())->toBe($pauses);
    $this->postJson(externalReceiveUrl($webhook), ['phone' => $contact->phone, 'event_id' => 'payment-1'])
        ->assertOk()->assertJsonPath('duplicate', true);
    expect(FlowExecution::count())->toBe($blocked ? 0 : 1);
})->with([
    ['bot', false], ['bot', true], ['open', false], ['open', true],
    ['in_progress', false], ['in_progress', true], ['completed', false], ['completed', true],
]);

test('manual pause blocks even authorized webhooks and preserves any previous execution', function () {
    extract(humanWebhookFixture('bot'));
    $old = app(FlowRuntime::class)->start($version, $contact->id, $thread->id, $connection, 'test');
    DB::table('automation_pauses')->insert(['workspace_id' => $workspace->id, 'uazapi_connection_id' => $connection->id,
        'contact_id' => $contact->id, 'reason' => 'manual', 'created_at' => now(), 'updated_at' => now()]);
    $this->postJson(externalReceiveUrl($webhook), ['phone' => $contact->phone])->assertOk();
    expect($webhook->receipts()->sole()->flow_result['status'])->toBe('paused')
        ->and($old->fresh()->status)->toBe('running')->and(FlowExecution::count())->toBe(1);
});

test('authorized delayed jobs revalidate current webhook permission and pauses before sending', function (string $change) {
    extract(humanWebhookFixture());
    $graph = ['nodes' => [
        ['id' => 'start', 'type' => 'start', 'data' => []],
        ['id' => 'content', 'type' => 'content', 'data' => ['items' => [
            ['id' => 'delay', 'kind' => 'delay', 'seconds' => 5, 'presence' => 'none'],
            ['id' => 'message', 'kind' => 'text', 'text' => 'Pagamento confirmado'],
        ]]],
    ], 'edges' => [['id' => 'edge', 'source' => 'start', 'sourceHandle' => 'next', 'target' => 'content']]];
    $version->update(['graph' => $graph]);
    $this->postJson(externalReceiveUrl($webhook), ['phone' => $contact->phone])->assertOk();
    $execution = FlowExecution::sole();
    $runtime = app(FlowRuntime::class);
    (new ProcessFlowExecution($execution->id))->handle($runtime);
    expect($execution->fresh()->context)->toHaveKey('resume_at');
    if ($change === 'revoke') {
        $webhook->update(['allow_during_human_service' => false]);
    } elseif ($change === 'disable') {
        $webhook->update(['status' => 'test']);
    } elseif ($change === 'manual') {
        app(FlowAutomationControl::class)->pause($thread, $user->id, null);
    } elseif ($change === 'human_reopened') {
        app(FlowAutomationControl::class)->humanOpened($thread);
    }
    $allowed = in_array($change, ['none', 'human_reopened']);
    $client = $this->mock(UazapiClient::class);
    if ($allowed) {
        $client->shouldReceive('sendText')->once()->andReturn(['id' => 'payment-message', 'status' => 'Sent']);
    } else {
        $client->shouldNotReceive('sendText');
    }
    $this->travel(6)->seconds();
    (new ProcessFlowExecution($execution->id))->handle($runtime);
    if ($allowed) {
        (new ProcessFlowExecution($execution->id))->handle($runtime);
    }
    expect($execution->fresh()->status)->toBe($allowed ? 'completed' : 'interrupted')
        ->and($thread->fresh()->status)->toBe('open')->and($thread->assigned_to_user_id)->toBe($user->id);
})->with(['none', 'revoke', 'disable', 'manual', 'human_reopened']);

test('authorized webhook replaces previous flow and stale jobs cannot resume it', function () {
    extract(humanWebhookFixture('bot'));
    $runtime = app(FlowRuntime::class);
    $old = $runtime->start($version, $contact->id, $thread->id, $connection, 'test');
    $field = $workspace->contactCustomFields()->create(['name' => 'Resposta', 'type' => 'text']);
    $waitId = DB::table('flow_waits')->insertGetId(['workspace_id' => $workspace->id, 'flow_execution_id' => $old->id,
        'node_id' => 'wait', 'field_id' => $field->id, 'expires_at' => now()->subSecond(), 'created_at' => now(), 'updated_at' => now()]);
    $menuId = DB::table('flow_menu_waits')->insertGetId(['workspace_id' => $workspace->id, 'flow_execution_id' => $old->id,
        'node_id' => 'menu', 'selection_token' => (string) str()->uuid(), 'effective_format' => 'text', 'retry_queue' => '[]',
        'created_at' => now(), 'updated_at' => now()]);
    $old->update(['status' => 'waiting_reply']);
    $thread->update(['status' => 'open', 'human_opened_at' => now()]);
    $this->postJson(externalReceiveUrl($webhook), ['phone' => $contact->phone])->assertOk();
    $new = FlowExecution::latest('id')->first();
    expect($old->fresh()->status)->toBe('interrupted')->and($old->fresh()->terminal_reason)->toBe('webhook')
        ->and(DB::table('flow_waits')->where('id', $waitId)->value('status'))->toBe('cancelled')
        ->and(DB::table('flow_menu_waits')->where('id', $menuId)->value('status'))->toBe('cancelled');
    (new ProcessFlowExecution($old->id))->handle($runtime);
    (new ExpireFlowWait($waitId))->handle();
    (new ProcessFlowMenu($menuId))->handle(app(FlowMenuRuntime::class));
    expect($old->fresh()->status)->toBe('interrupted')
        ->and(FlowExecution::whereIn('status', FlowExecutionManager::ACTIVE)->pluck('id')->all())->toBe([$new->id]);
});

test('webhook permission is inherited by flow jumps and cannot cross workspaces', function () {
    extract(humanWebhookFixture());
    $this->postJson(externalReceiveUrl($webhook), ['phone' => $contact->phone])->assertOk();
    $execution = FlowExecution::sole();
    app(FlowExecutionManager::class)->handoff($execution, $version);
    $next = FlowExecution::latest('id')->first();
    expect(app(FlowRuntime::class)->canSend($next))->toBeTrue()
        ->and($next->context['external_webhook_id'])->toBe($webhook->id);
    [, , $foreign] = externalFixture();
    $foreign->update(['status' => 'active', 'allow_during_human_service' => true]);
    $next->update(['context' => ['external_webhook_id' => $foreign->id, 'allow_during_human_service' => true]]);
    expect(app(FlowRuntime::class)->canSend($next))->toBeFalse();
});

test('only the authorized flow consumes replies and conventional triggers remain blocked during human service', function () {
    extract(humanWebhookFixture());
    $this->postJson(externalReceiveUrl($webhook), ['phone' => $contact->phone])->assertOk();
    $execution = FlowExecution::sole();
    $execution->update(['status' => 'waiting_reply']);
    $field = $workspace->contactCustomFields()->create(['name' => 'Resposta', 'type' => 'text']);
    DB::table('flow_waits')->insert(['workspace_id' => $workspace->id, 'flow_execution_id' => $execution->id,
        'node_id' => 'wait', 'field_id' => $field->id, 'expires_at' => now()->addMinute(), 'created_at' => now(), 'updated_at' => now()]);
    DB::table('flow_keyword_triggers')->insert(['workspace_id' => $workspace->id, 'uazapi_connection_id' => $connection->id,
        'flow_id' => $flow->id, 'term' => 'Comprar', 'operator' => 'exact', 'interrupt_active' => true, 'position' => 0,
        'created_at' => now(), 'updated_at' => now()]);
    DB::table('flow_trigger_settings')->insert(['workspace_id' => $workspace->id, 'uazapi_connection_id' => $connection->id,
        'welcome_flow_id' => $flow->id, 'default_flow_id' => $flow->id, 'created_at' => now(), 'updated_at' => now()]);
    $this->partialMock(FlowMessageGrouping::class)->shouldReceive('receive')->once();
    $processor = app(FlowInboundProcessor::class);
    $processor->handle($connection, $thread, ['id' => 'reply-1', 'text' => 'Comprar']);
    expect($execution->fresh()->status)->toBe('waiting_reply')->and(FlowExecution::count())->toBe(1);
    app(FlowRuntime::class)->finish($execution, 'completed');
    $processor->handle($connection, $thread, ['id' => 'reply-2', 'text' => 'Comprar']);
    $processor->handle($connection, $thread, ['id' => 'reply-3', 'text' => 'Outra mensagem']);
    expect(FlowExecution::count())->toBe(1)->and($thread->fresh()->status)->toBe('open');
});
