<?php

// Run only against a disposable, migrated PostgreSQL database or test schema.
use App\Http\Controllers\Workspace\ExternalWebhookController;
use App\Models\Contact;
use App\Models\ExternalWebhook;
use App\Models\ExternalWebhookEvent;
use App\Models\FlowExecution;
use App\Models\UazapiConnection;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$isolatedDatabase = str_starts_with((string) config('database.connections.pgsql.database'), 'chait_webhook_test_');
$isolatedSchema = config('database.connections.pgsql.database') === 'chait_test'
    && str_starts_with((string) config('database.connections.pgsql.search_path'), 'chait_webhook_test_')
    && DB::selectOne('select current_schema() as schema')->schema === config('database.connections.pgsql.search_path');
if (! $app->environment('testing') || config('database.default') !== 'pgsql'
    || (! $isolatedDatabase && ! $isolatedSchema)
    || config('database.connections.pgsql.url')) {
    throw new RuntimeException('Use a disposable chait_webhook_test_* database, or a chait_webhook_test_* schema in chait_test, with APP_ENV=testing and DB_URL empty.');
}
Queue::fake();
function eventVerify(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}
if (($argv[1] ?? '') === 'worker') {
    [, , $id, $barrier] = $argv;
    $deadline = microtime(true) + 15;
    while (! is_file($barrier)) {
        eventVerify(microtime(true) < $deadline, 'Barrier timeout');
        usleep(10000);
    }
    $webhook = ExternalWebhook::findOrFail($id);
    $request = Request::create('/webhooks/'.$webhook->endpoint_key, 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'],
        json_encode(['event_id' => 'concurrent-event', 'phone' => '5527999999999', 'name' => 'Fixture']));
    $response = app()->call([app(ExternalWebhookController::class), 'receive'], ['request' => $request, 'endpointKey' => $webhook->endpoint_key]);
    eventVerify($response->getStatusCode() === 200, 'Reception failed');
    echo $response->getContent();
    exit(0);
}
$user = User::factory()->create();
$workspace = $user->fresh()->currentWorkspace;
UazapiConnection::factory()->create(['workspace_id' => $workspace->id]);
$graph = ['nodes' => [['id' => 'start', 'type' => 'start', 'data' => []]], 'edges' => []];
$flow = $workspace->flows()->create(['name' => 'Concurrency fixture', 'graph' => $graph]);
$version = $flow->versions()->create(['workspace_id' => $workspace->id, 'version' => 1, 'graph' => $graph, 'published_at' => now()]);
$flow->update(['is_active' => true, 'published_version_id' => $version->id]);
$webhook = ExternalWebhook::create(['workspace_id' => $workspace->id, 'name' => 'Events race', 'endpoint_key' => bin2hex(random_bytes(32)), 'status' => 'active', 'payload_fields' => [],
    'mappings' => [['source_path' => ['phone'], 'target_kind' => 'native', 'target' => 'phone']],
    'tag_rules' => [['condition' => null, 'add' => [], 'remove' => [], 'flow_id' => $flow->id]]]);
$barrier = sys_get_temp_dir().'/chait-event-barrier-'.bin2hex(random_bytes(8));
$processes = [];
try {
    // Make sure both workers are waiting at the database lock before releasing it.
    DB::beginTransaction();
    DB::table('workspaces')->where('id', $workspace->id)->lockForUpdate()->first();
    foreach ([1, 2] as $i) {
        $process = new Process([PHP_BINARY, __FILE__, 'worker', (string) $webhook->id, $barrier]);
        $process->setTimeout(30);
        $process->start();
        $processes[] = $process;
    }
    touch($barrier);
    $deadline = microtime(true) + 15;
    do {
        DB::select('select pg_stat_clear_snapshot()');
        foreach ($processes as $process) {
            eventVerify($process->isRunning(), 'Worker exited before acquiring lock: '.$process->getErrorOutput().$process->getOutput());
        }
        $waiting = DB::selectOne("select count(*) as count from pg_stat_activity where datname = current_database() and pid != pg_backend_pid() and wait_event_type = 'Lock'")->count;
        eventVerify(microtime(true) < $deadline, 'Workers did not contend on the database lock');
        usleep(10000);
    } while ($waiting < 2);
    DB::commit();
    $responses = [];
    foreach ($processes as $process) {
        $process->wait();
        eventVerify($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());
        $responses[] = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }
    eventVerify(count(array_filter($responses, fn ($response) => $response['duplicate'])) === 1, 'Expected exactly one duplicate');
    eventVerify(Contact::where('workspace_id', $workspace->id)->count() === 1, 'Expected one contact');
    eventVerify(ExternalWebhookEvent::where('external_webhook_id', $webhook->id)->count() === 1, 'Expected one committed event');
    eventVerify(FlowExecution::where('workspace_id', $workspace->id)->count() === 1, 'Expected one flow execution');
    eventVerify($webhook->receipts()->count() === 2, 'Expected two attempt receipts');
    echo "Concurrent webhook event passed: one event, one contact, one flow, two receipts and one duplicate.\n";

    // Unlike RefreshDatabase tests, this process really commits and runs after-commit callbacks.
    ExternalWebhookEvent::updated(function () {
        DB::afterCommit(fn () => throw new RuntimeException('Simulated after-commit dispatch outage'));
    });
    $request = Request::create('/webhooks/'.$webhook->endpoint_key, 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'],
        json_encode(['event_id' => 'after-commit-failure', 'phone' => '5527999999999']));
    $receive = fn () => app()->call([app(ExternalWebhookController::class), 'receive'], ['request' => $request, 'endpointKey' => $webhook->endpoint_key]);
    try {
        eventVerify($receive()->getStatusCode() === 500, 'Expected an after-commit error');
    } finally {
        ExternalWebhookEvent::flushEventListeners();
    }
    eventVerify($webhook->receipts()->latest('id')->first()->status === 'processed', 'Committed receipt was overwritten');
    $count = FlowExecution::where('workspace_id', $workspace->id)->count();
    $response = $receive();
    eventVerify($response->getStatusCode() === 200 && $response->getData(true)['duplicate'], 'Committed event did not return idempotent success');
    eventVerify(FlowExecution::where('workspace_id', $workspace->id)->count() === $count, 'Retry created another execution');
    echo "After-commit failure passed: committed receipt preserved, retry returned duplicate and did not restart the flow.\n";
} finally {
    if (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    foreach ($processes as $process) {
        if ($process->isRunning()) {
            $process->stop();
        }
    }
    @unlink($barrier);
}
