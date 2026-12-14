<?php

use App\Jobs\ProcessFlowExecution;
use App\Models\Campaign;
use App\Models\Contact;
use App\Models\FlowExecution;
use App\Models\Tag;
use App\Models\Thread;
use App\Models\UazapiConnection;
use App\Models\User;
use App\Models\WorkspaceMembership;
use App\Services\Campaigns\CampaignEligibility;
use App\Services\Campaigns\CampaignScheduler;
use App\Services\Campaigns\CampaignService;
use App\Services\Chat\TransportContext;
use App\Services\Contacts\LeadFilterService;
use App\Services\Flows\FlowAutomationControl;
use App\Services\Flows\FlowExecutionManager;
use App\Services\Flows\FlowRuntime;
use App\Services\Uazapi\UazapiClient;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;

function campaignFixture(int $count = 2): array
{
    test()->travelTo(Carbon::parse('2026-12-14 15:00:00', 'UTC'));
    Queue::fake();
    config(['campaigns.enabled' => true]);
    $user = User::factory()->create();
    $workspace = $user->fresh()->currentWorkspace;
    $workspace->update(['timezone' => 'America/Sao_Paulo']);
    $connection = UazapiConnection::factory()->create(['workspace_id' => $workspace->id]);
    $contacts = Contact::factory()->count($count)->create(['workspace_id' => $workspace->id]);
    foreach ($contacts as $contact) {
        Thread::factory()->create(['workspace_id' => $workspace->id, 'contact_id' => $contact->id, 'uazapi_connection_id' => $connection->id, 'status' => 'bot', 'human_opened_at' => null]);
    }
    $graph = ['nodes' => [['id' => 'start', 'type' => 'start', 'data' => []]], 'edges' => []];
    $flow = $workspace->flows()->create(['name' => 'Oferta', 'graph' => $graph]);
    $version = $flow->versions()->create(['workspace_id' => $workspace->id, 'version' => 1, 'graph' => $graph, 'published_at' => now()]);
    $flow->update(['published_version_id' => $version->id, 'is_active' => true]);
    $input = ['name' => 'Campanha', 'flow_id' => $flow->id, 'confirmation_key' => (string) str()->uuid(), 'filters' => ['version' => 1],
        'interval_min_seconds' => 30, 'interval_max_seconds' => 90, 'window_start' => '07:00', 'window_end' => '21:00',
        'interrupt_active_flow' => false, 'confirm_all' => true, 'confirm_audience' => true];

    return compact('user', 'workspace', 'connection', 'contacts', 'flow', 'version', 'input');
}
function campaignConfirm(array $f, array $override = []): Campaign
{
    return app(CampaignService::class)->confirm($f['workspace'], $f['user'], array_replace($f['input'], $override));
}
function campaignRun(array $f): void
{
    app(CampaignScheduler::class)->execute($f['workspace']->id);
}

test('campaign freezes its audience in one snapshot and confirmation is idempotent', function () {
    $f = campaignFixture();
    $c = campaignConfirm($f);
    Contact::factory()->create(['workspace_id' => $f['workspace']->id]);
    expect($c->leads()->count())->toBe(2)->and(campaignConfirm($f)->id)->toBe($c->id)->and(Campaign::count())->toBe(1);
    expect(fn () => campaignConfirm($f, ['name' => 'Outro']))->toThrow(HttpException::class);
});

test('campaign audience filters the inbound 24h window at the exact boundary', function (string $window, array $indexes) {
    $f = campaignFixture(5);
    foreach ([now()->subHours(24)->addSecond(), now()->subHours(24), now()->subHours(25), null] as $i => $inbound) {
        $f['contacts'][$i]->threads()->update(['last_inbound_at' => $inbound, 'last_message_at' => now(), 'last_message_direction' => 'outbound']);
    }
    $f['contacts'][4]->threads()->delete();
    // A thread in another workspace must not open this lead's window.
    $foreign = campaignFixture(1);
    $foreign['contacts'][0]->threads()->update(['contact_id' => $f['contacts'][3]->id, 'last_inbound_at' => now()]);
    $filters = ['window_24h' => $window];
    $ids = collect($indexes)->map(fn ($i) => $f['contacts'][$i]->id)->all();
    $this->actingAs($f['user'])->postJson(route('workspaces.campaigns.preview', $f['workspace']), ['filters' => $filters])
        ->assertOk()->assertJsonPath('leads.total', count($ids));
    $campaign = campaignConfirm($f, ['filters' => $filters, 'confirm_all' => $window === 'all']);
    expect($campaign->filters['window_24h'])->toBe($window)
        ->and($campaign->leads()->orderBy('lead_id')->pluck('lead_id')->all())->toBe($ids);
})->with([
    'all' => ['all', [0, 1, 2, 3, 4]],
    'inside' => ['active', [0]],
    'outside' => ['inactive', [1, 2, 3, 4]],
]);

test('campaign rechecks the 24h window before starting a recipient', function () {
    $f = campaignFixture(1);
    $f['contacts'][0]->threads()->update(['last_inbound_at' => now()->subHours(24)->addSecond()]);
    $campaign = campaignConfirm($f, ['filters' => ['window_24h' => 'active'], 'confirm_all' => false]);
    $this->travelTo(now()->addSecond());
    campaignRun($f);
    expect(FlowExecution::count())->toBe(0)
        ->and($campaign->leads()->sole()->reason_code)->toBe('filters_changed');
});

test('campaign rejects invalid 24h window filters', function ($value) {
    $f = campaignFixture();
    $this->actingAs($f['user'])->postJson(route('workspaces.campaigns.preview', $f['workspace']), ['filters' => ['window_24h' => $value]])
        ->assertUnprocessable()->assertJsonValidationErrors('window_24h');
})->with(['invalid' => ['invalid'], 'array' => [['active']]]);

test('leads and campaigns filter open human attendance within the workspace', function (string $attendance, array $indexes) {
    $f = campaignFixture(7);
    foreach (['open', 'in_progress', 'closed', 'bot', 'open'] as $i => $status) {
        $f['contacts'][$i]->threads()->update(['status' => $status, 'human_opened_at' => $i === 4 ? null : now()]);
    }
    $f['contacts'][5]->threads()->delete();
    Thread::factory()->create(['workspace_id' => $f['workspace']->id, 'contact_id' => $f['contacts'][6]->id,
        'uazapi_connection_id' => $f['connection']->id, 'status' => 'in_progress', 'human_opened_at' => now()]);
    // An open thread in another workspace must not count as attendance here.
    $foreign = campaignFixture(1);
    $foreign['contacts'][0]->threads()->update(['contact_id' => $f['contacts'][5]->id, 'status' => 'open', 'human_opened_at' => now()]);
    $filters = ['attendance' => $attendance];
    $ids = collect($indexes)->map(fn ($i) => $f['contacts'][$i]->id)->all();
    $this->actingAs($f['user'])->get(route('workspaces.leads.index', $f['workspace']).'?'.http_build_query($filters))
        ->assertOk()->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page
            ->where('filters.attendance', $attendance)
            ->where('leads.total', count($ids))
            ->where('leads.data', fn ($leads) => collect($leads)->pluck('id')->sort()->values()->all() === $ids));
    $this->postJson(route('workspaces.campaigns.preview', $f['workspace']), ['filters' => $filters])
        ->assertOk()->assertJsonPath('leads.total', count($ids));
    $campaign = campaignConfirm($f, ['filters' => $filters, 'confirm_all' => $attendance === 'all']);
    expect($campaign->filters['attendance'])->toBe($attendance)
        ->and($campaign->leads()->orderBy('lead_id')->pluck('lead_id')->all())->toBe($ids);
})->with([
    'all attendance' => ['all', [0, 1, 2, 3, 4, 5, 6]],
    'open attendance' => ['open', [0, 1, 6]],
    'without open attendance' => ['not_open', [2, 3, 4, 5]],
]);

test('leads and campaigns reject invalid attendance filters', function ($value) {
    $f = campaignFixture();
    $this->actingAs($f['user'])->getJson(route('workspaces.leads.index', $f['workspace']).'?'.http_build_query(['attendance' => $value]))
        ->assertUnprocessable()->assertJsonValidationErrors('attendance');
    $this->postJson(route('workspaces.campaigns.preview', $f['workspace']), ['filters' => ['attendance' => $value]])
        ->assertUnprocessable()->assertJsonValidationErrors('attendance');
})->with(['invalid attendance' => ['invalid'], 'attendance array' => [['open']]]);

test('campaign starts exactly once per recipient and persists the randomized interval', function () {
    $f = campaignFixture();
    $c = campaignConfirm($f);
    campaignRun($f);
    $next = $c->fresh()->next_dispatch_at;
    expect(FlowExecution::count())->toBe(1)->and($c->leads()->where('status', 'started')->count())->toBe(1)
        ->and((int) now()->diffInSeconds($next))->toBeBetween(30, 90);
    campaignRun($f);
    expect(FlowExecution::count())->toBe(1)->and($c->fresh()->next_dispatch_at->equalTo($next))->toBeTrue();
    $this->travelTo($next);
    campaignRun($f);
    campaignRun($f);
    expect(FlowExecution::count())->toBe(2)->and($c->fresh()->status)->toBe('completed')->and($c->fresh()->owns_slot)->toBeFalse();
    expect(FlowExecution::where('status', 'running')->count())->toBe(2);
});

test('filters and destination are revalidated without replacing recipients', function () {
    $f = campaignFixture(3);
    $tag = Tag::factory()->create(['workspace_id' => $f['workspace']->id]);
    foreach ($f['contacts'] as $contact) {
        $contact->tags()->attach($tag->id, ['workspace_id' => $f['workspace']->id]);
    }
    $c = campaignConfirm($f, ['filters' => ['version' => 1, 'criteria' => [['field' => 'tag', 'operator' => 'has', 'value' => (string) $tag->id]]]]);
    $f['contacts'][0]->tags()->detach();
    $f['contacts'][1]->channels()->delete();
    $f['contacts'][1]->update(['phone' => null]);
    campaignRun($f);
    expect($c->leads()->count())->toBe(3)->and($c->leads()->where('reason_code', 'filters_changed')->count())->toBe(1)
        ->and($c->leads()->where('reason_code', 'invalid_destination')->count())->toBe(1)->and(FlowExecution::count())->toBe(1)->and($c->fresh()->status)->toBe('completed');
});

test('campaign respects the exclusive daily end and workspace timezone', function () {
    $f = campaignFixture(1);
    $c = campaignConfirm($f);
    $this->travelTo(now()->setTime(0, 0)->addDay()); // 21:00 in São Paulo
    campaignRun($f);
    expect(FlowExecution::count())->toBe(0)->and($c->fresh()->status)->toBe('waiting_window')
        ->and($c->fresh()->next_dispatch_at->format('Y-m-d H:i'))->toBe('2026-12-15 10:00');
    $this->travelTo($c->fresh()->next_dispatch_at);
    campaignRun($f);
    expect(FlowExecution::count())->toBe(1);
});

test('future campaign does not block eligible campaigns and owner pause blocks the queue', function () {
    $f = campaignFixture();
    $future = campaignConfirm($f, ['scheduled_at' => '2026-12-15T12:00']);
    $first = campaignConfirm($f, ['confirmation_key' => (string) str()->uuid()]);
    $second = campaignConfirm($f, ['confirmation_key' => (string) str()->uuid()]);
    campaignRun($f);
    expect($first->fresh()->owns_slot)->toBeTrue()->and($future->fresh()->owns_slot)->toBeFalse();
    app(CampaignService::class)->control($f['workspace'], $f['user'], $first->id, 'pause');
    $this->travel(2)->days();
    campaignRun($f);
    expect(FlowExecution::count())->toBe(1)->and($second->fresh()->owns_slot)->toBeFalse();
    app(CampaignService::class)->control($f['workspace'], $f['user'], $first->id, 'cancel');
    campaignRun($f);
    expect($future->leads()->where('status', 'started')->count())->toBe(1)->and($second->leads()->where('status', 'pending')->count())->toBe(2);
});

test('cancel and delete only cancel pending admissions and preserve the audit', function () {
    $f = campaignFixture();
    $c = campaignConfirm($f);
    campaignRun($f);
    app(CampaignService::class)->control($f['workspace'], $f['user'], $c->id, 'delete');
    campaignRun($f);
    expect(FlowExecution::first()->status)->toBe('running')->and($c->fresh()->status)->toBe('cancelled')
        ->and($c->fresh()->archived_at)->not->toBeNull()->and($c->leads()->where('status', 'cancelled')->count())->toBe(1);
    $this->actingAs($f['user'])->get(route('workspaces.campaigns.show', [$f['workspace'], $c]))->assertNotFound();
});

test('resume respects the persisted interval without restarting processed leads', function () {
    $f = campaignFixture();
    $c = campaignConfirm($f);
    campaignRun($f);
    $next = $c->fresh()->next_dispatch_at;
    app(CampaignService::class)->control($f['workspace'], $f['user'], $c->id, 'pause');
    app(CampaignService::class)->control($f['workspace'], $f['user'], $c->id, 'resume');
    campaignRun($f);
    expect(FlowExecution::count())->toBe(1);
    $this->travelTo($next);
    campaignRun($f);
    expect(FlowExecution::count())->toBe(2);
});

test('active flow is preserved by default and interrupted through the runtime when requested', function (bool $interrupt) {
    $f = campaignFixture(1);
    $contact = $f['contacts'][0];
    $thread = $contact->threads()->first();
    $old = app(FlowRuntime::class)->start($f['version'], $contact->id, $thread->id, $f['connection'], 'manual');
    $c = campaignConfirm($f, ['interrupt_active_flow' => $interrupt]);
    campaignRun($f);
    expect($old->fresh()->status)->toBe($interrupt ? 'interrupted' : 'running')
        ->and(FlowExecution::count())->toBe($interrupt ? 2 : 1)
        ->and($c->leads()->first()->status)->toBe($interrupt ? 'started' : 'skipped');
    if ($interrupt) {
        app(FlowRuntime::class)->run($old->id);
        expect($old->fresh()->status)->toBe('interrupted');
    }
})->with([true, false]);

test('manual and human pauses cannot be bypassed by interruption', function (string $kind) {
    $f = campaignFixture(1);
    $thread = $f['contacts'][0]->threads()->first();
    if ($kind === 'manual') {
        app(FlowAutomationControl::class)->pause($thread, $f['user']->id, null);
    } else {
        $thread->update(['status' => 'open', 'human_opened_at' => now()]);
    }
    $c = campaignConfirm($f, ['interrupt_active_flow' => true]);
    campaignRun($f);
    expect(FlowExecution::count())->toBe(0)->and($c->leads()->first()->reason_code)->toBe('automation_paused');
})->with(['manual', 'human']);

test('disconnected connection blocks the campaign without discarding the audience', function () {
    $f = campaignFixture();
    $c = campaignConfirm($f);
    $f['connection']->update(['status' => 'disconnected']);
    campaignRun($f);
    expect($c->fresh()->blocked_reason)->toBe('connection_unavailable')->and($c->leads()->where('status', 'pending')->count())->toBe(2);
    $f['connection']->update(['status' => 'connected']);
    $this->travel(61)->seconds();
    campaignRun($f);
    expect(FlowExecution::count())->toBe(1);
});

test('production activation gate prevents admissions', function () {
    $f = campaignFixture();
    $c = campaignConfirm($f);
    config(['campaigns.enabled' => false]);
    campaignRun($f);
    expect(FlowExecution::count())->toBe(0)->and($c->fresh()->blocked_reason)->toBe('activation_required');
});

test('the selected flow is locked through queued scheduled and paused campaigns then released', function (string $state) {
    $f = campaignFixture(1);
    $c = campaignConfirm($f, $state === 'scheduled' ? ['scheduled_at' => '2026-12-15T12:00'] : []);
    if ($state === 'paused') {
        app(CampaignService::class)->control($f['workspace'], $f['user'], $c->id, 'pause');
    }
    $root = route('workspaces.flows.edit', [$f['workspace'], $f['flow']]);
    $this->actingAs($f['user'])->postJson($root.'/deactivate')->assertConflict();
    $this->deleteJson($root)->assertConflict();
    $this->postJson($root.'/edit-lock', ['token' => (string) str()->uuid()])->assertConflict();
    app(CampaignService::class)->control($f['workspace'], $f['user'], $c->id, 'cancel');
    $this->postJson($root.'/edit-lock', ['token' => (string) str()->uuid()])->assertOk();
})->with(['queued', 'scheduled', 'paused']);

test('campaign endpoints require workspace administration and reject foreign resources', function () {
    $f = campaignFixture();
    $other = User::factory()->create();
    $c = campaignConfirm($f);
    $this->actingAs($other)->get(route('workspaces.campaigns.index', $f['workspace']))->assertForbidden();
    $this->get(route('workspaces.campaigns.show', [$other->fresh()->currentWorkspace, $c]))->assertNotFound();
    WorkspaceMembership::create(['workspace_id' => $f['workspace']->id, 'user_id' => $other->id, 'role' => 'agent', 'joined_at' => now(), 'can_manage_flows' => true]);
    $this->get(route('workspaces.campaigns.index', $f['workspace']))->assertForbidden();
    $foreign = Tag::factory()->create(['workspace_id' => $other->fresh()->currentWorkspace->id]);
    expect(fn () => campaignConfirm($f, ['filters' => ['tag_ids' => [$foreign->id]]]))->toThrow(ValidationException::class);
    expect(fn () => campaignConfirm($f, ['confirmation_key' => (string) str()->uuid(), 'flow_id' => $other->fresh()->currentWorkspace->flows()->create(['name' => 'Outro', 'graph' => []])->id]))->toThrow(ModelNotFoundException::class);
});

test('preview and shared CRM filter use the same scoped query', function () {
    $f = campaignFixture(3);
    $tag = Tag::factory()->create(['workspace_id' => $f['workspace']->id]);
    $f['contacts'][0]->tags()->attach($tag->id, ['workspace_id' => $f['workspace']->id]);
    $filters = ['version' => 1, 'criteria' => [['field' => 'tag', 'operator' => 'not_has', 'value' => (string) $tag->id]]];
    $query = app(LeadFilterService::class)->query($f['workspace'], app(LeadFilterService::class)->validate($f['workspace'], $filters));
    expect($query->count())->toBe(2);
    $this->actingAs($f['user'])->postJson(route('workspaces.campaigns.preview', $f['workspace']), ['filters' => $filters])->assertOk()->assertJsonPath('leads.total', 2);
    $c = campaignConfirm($f, ['filters' => $filters]);
    expect($c->leads()->pluck('lead_id')->all())->toEqual($query->orderBy('id')->pluck('id')->all());
});

test('manual authorization records do not block campaign admission or subsequent sends', function () {
    $f = campaignFixture(1);
    $f['contacts'][0]->update(['campaign_opted_out_at' => now()]);
    $c = campaignConfirm($f);
    campaignRun($f);
    $execution = FlowExecution::sole();
    expect(app(FlowRuntime::class)->canSend($execution))->toBeTrue();
    expect(app(FlowRuntime::class)->canSend($execution))->toBeTrue()->and(app(FlowRuntime::class)->isPaused($execution))->toBeFalse()->and($c->fresh()->status)->toBe('completed');
    $execution->forceFill(['campaign_lead_id' => null, 'trigger_source' => 'flow_jump', 'context' => ['campaign_origin' => true]])->save();
    expect(app(CampaignEligibility::class)->canSend($execution))->toBeTrue();
    $f['contacts'][0]->channels()->delete();
    $f['contacts'][0]->update(['phone' => null]);
    expect(app(CampaignEligibility::class)->canSend($execution))->toBeFalse();
});

test('failure between admission and recipient persistence rolls back and retries without duplication', function () {
    $f = campaignFixture(1);
    $c = campaignConfirm($f);
    $real = new FlowExecutionManager;
    $this->partialMock(FlowExecutionManager::class, function ($mock) use ($real) {
        $mock->shouldReceive('start')->once()->andReturnUsing(function (...$args) use ($real) {
            $real->start(...$args);
            throw new RuntimeException('simulated crash');
        });
    });
    campaignRun($f);
    expect(FlowExecution::count())->toBe(0)->and($c->leads()->first()->status)->toBe('pending')->and($c->fresh()->blocked_reason)->toBe('processing_error');
    $this->app->instance(FlowExecutionManager::class, $real);
    $this->travel(61)->seconds();
    campaignRun($f);
    campaignRun($f);
    expect(FlowExecution::count())->toBe(1)->and($c->leads()->first()->execution_id)->toBe(FlowExecution::first()->id);
});

test('invalid or empty configuration cannot reserve a flow', function (array $override) {
    $f = campaignFixture();
    expect(fn () => campaignConfirm($f, $override))->toThrow(ValidationException::class);
    expect(Campaign::count())->toBe(0);
})->with([
    [['window_start' => '21:00', 'window_end' => '07:00']], [['interval_min_seconds' => 0]], [['interval_max_seconds' => 29]],
    [['confirm_audience' => false]], [['confirm_all' => false]], [['scheduled_at' => '2026-12-13T12:00']], [['filters' => ['search' => 'inexistente']]], [['filters' => ['criteria' => 'invalid']]], [['filters' => ['criteria' => [null]]]],
]);

test('parallel workers serialize admission and pause cancel races in PostgreSQL', function () {
    $schema = 'chait_campaign_'.bin2hex(random_bytes(12));
    $original = DB::getDefaultConnection();
    $base = config('database.connections.pgsql');
    config(['database.connections.campaign_admin' => $base, 'database.connections.campaign_parallel' => [...$base, 'search_path' => $schema]]);
    $admin = DB::connection('campaign_admin');
    $admin->statement('CREATE SCHEMA "'.$schema.'"');
    try {
        expect(Artisan::call('migrate', ['--database' => 'campaign_parallel', '--force' => true]))->toBe(0);
        DB::setDefaultConnection('campaign_parallel');
        $f = campaignFixture(3);
        $c = campaignConfirm($f);
        $env = ['APP_ENV' => 'testing', 'APP_KEY' => config('app.key'), 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'chait_test',
            'DB_HOST' => $base['host'], 'DB_PORT' => (string) $base['port'], 'DB_USERNAME' => $base['username'], 'DB_PASSWORD' => $base['password'],
            'DB_SCHEMA' => $schema, 'DB_URL' => '', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array', 'BCRYPT_ROUNDS' => '4'];
        $race = function (array $actions, Campaign $campaign) use ($env, $f) {
            $barrier = sys_get_temp_dir().'/chait_campaign_barrier_'.bin2hex(random_bytes(12));
            mkdir($barrier, 0700);
            try {
                $workers = array_map(fn ($action) => new Process([PHP_BINARY, base_path('tests/Support/campaign-worker.php'), (string) $f['workspace']->id, (string) $campaign->id, $action, $barrier], base_path(), $env), $actions);
                foreach ($workers as $worker) {
                    $worker->setTimeout(20);
                    $worker->start();
                }
                foreach ($workers as $worker) {
                    $worker->wait();
                    expect($worker->isSuccessful())->toBeTrue($worker->getErrorOutput());
                }
            } finally {
                foreach (glob($barrier.'/*') as $file) {
                    unlink($file);
                } rmdir($barrier);
            }
        };
        $race(['dispatch', 'dispatch'], $c);
        expect(FlowExecution::count())->toBe(1)->and($c->leads()->where('status', 'started')->count())->toBe(1);
        $race(['dispatch', 'pause'], $c);
        expect($c->fresh()->status)->toBe('paused')->and(FlowExecution::count())->toBe(1);
        app(CampaignService::class)->control($f['workspace'], $f['user'], $c->id, 'resume');
        $c->update(['next_dispatch_at' => now()->subSecond()]);
        $race(['dispatch', 'cancel'], $c);
        expect($c->fresh()->status)->toBe('cancelled')->and($c->leads()->where('status', 'pending')->count())->toBe(0);
        $count = FlowExecution::count();
        campaignRun($f);
        expect(FlowExecution::count())->toBe($count);
        expect($c->leads()->where('status', 'started')->count())->toBe($count)->and($c->leads()->where('status', 'cancelled')->count())->toBe(3 - $count);
    } finally {
        DB::setDefaultConnection($original);
        DB::purge('campaign_parallel');
        $admin->statement('DROP SCHEMA "'.$schema.'" CASCADE');
        DB::purge('campaign_admin');
    }
});

test('a lost after commit notification recovers the same execution after the campaign completes', function () {
    $f = campaignFixture(1);
    $c = campaignConfirm($f);
    campaignRun($f);
    $execution = FlowExecution::sole();
    expect($c->fresh()->status)->toBe('completed');
    Queue::fake();
    $this->travel(2)->minutes();
    app(CampaignScheduler::class)->tick();
    Queue::assertPushed(ProcessFlowExecution::class, fn ($job) => $job->executionId === $execution->id);
    campaignRun($f);
    expect(FlowExecution::count())->toBe(1)->and($c->leads()->first()->execution_id)->toBe($execution->id);
});

test('the flow stays locked until every campaign referencing it has ended', function () {
    $f = campaignFixture(1);
    $first = campaignConfirm($f);
    $second = campaignConfirm($f, ['confirmation_key' => (string) str()->uuid()]);
    app(CampaignService::class)->control($f['workspace'], $f['user'], $first->id, 'cancel');
    expect(fn () => app(CampaignService::class)->assertFlowAvailable($f['flow']))->toThrow(HttpException::class);
    app(CampaignService::class)->control($f['workspace'], $f['user'], $second->id, 'delete');
    app(CampaignService::class)->assertFlowAvailable($f['flow']);
    expect($f['flow']->fresh()->is_active)->toBeTrue();
});

test('separate workspaces dispatch independently and never share recipients', function () {
    $first = campaignFixture(2);
    $second = campaignFixture(2);
    $a = campaignConfirm($first);
    $b = campaignConfirm($second);
    campaignRun($first);
    campaignRun($second);
    expect($a->fresh()->owns_slot)->toBeTrue()->and($b->fresh()->owns_slot)->toBeTrue();
    expect(FlowExecution::where('workspace_id', $first['workspace']->id)->count())->toBe(1)
        ->and(FlowExecution::where('workspace_id', $second['workspace']->id)->count())->toBe(1);
    expect(array_intersect($a->leads()->pluck('lead_id')->all(), $b->leads()->pluck('lead_id')->all()))->toBe([]);
});

test('invalid campaign destination is enforced at the shared provider transport before any request', function () {
    $f = campaignFixture(1);
    campaignConfirm($f);
    campaignRun($f);
    $f['contacts'][0]->channels()->delete();
    $f['contacts'][0]->update(['phone' => null]);
    config(['chat.enabled' => false]);
    $context = app(TransportContext::class);
    $context->executionId = FlowExecution::sole()->id;
    try {
        expect(fn () => app(UazapiClient::class)->sendText($f['connection'], '5511999999999', 'Teste'))
            ->toThrow(HttpException::class);
        Http::assertNothingSent();
    } finally {
        $context->executionId = null;
    }
});

test('a connection without credentials blocks admissions without consuming recipients', function () {
    $f = campaignFixture(1);
    $c = campaignConfirm($f);
    $f['connection']->update(['instance_token' => null]);
    campaignRun($f);
    expect($c->fresh()->blocked_reason)->toBe('connection_unavailable')->and($c->leads()->first()->status)->toBe('pending');
});
