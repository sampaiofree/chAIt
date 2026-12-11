<?php

// Isolated PostgreSQL schema; fake provider only. No production data or real HTTP.
use App\Http\Controllers\Workspace\PreviousUazapiChatController;
use App\Http\Controllers\Workspace\UazapiChatController;
use App\Models\Contact;
use App\Models\Message;
use App\Models\Thread;
use App\Models\UazapiConnection;
use App\Models\User;
use App\Services\Chat\ChatHistory;
use App\Services\Chat\MessagePersistenceService;
use App\Services\Uazapi\UazapiClient;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';
Dotenv\Dotenv::createImmutable(dirname(__DIR__, 2), '.env.testing')->safeLoad();
putenv('APP_ENV=testing');
$_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'testing';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing') || config('database.connections.pgsql.database') !== 'chait_test') {
    throw new RuntimeException('Requires .env.testing and chait_test.');
}
$child = ($argv[1] ?? '') === 'child';
$schema = $child ? ($argv[2] ?? '') : 'chait_history_'.bin2hex(random_bytes(12));
if (! preg_match('/^chait_history_[a-f0-9]{24}$/D', $schema)) {
    throw new RuntimeException('Unsafe test schema.');
}
config(['chat.enabled' => false, 'chat.history_capture_enabled' => true, 'chat.history_sync_enabled' => false, 'broadcasting.default' => 'null', 'services.uazapi.base_url' => 'https://provider.test', 'cache.default' => 'redis', 'cache.prefix' => $schema]);
if (! $child) {
    DB::statement('CREATE SCHEMA "'.$schema.'"');
}
config(['database.connections.pgsql.search_path' => $schema]);
DB::purge('pgsql');

if ($child) {
    $thread = Thread::findOrFail((int) ($argv[3] ?? 0));
    if (($argv[4] ?? '') === 'lease') {
        $lock = Cache::lock('cross-process-lease', 20);
        if (! $lock->get()) {
            echo "blocked\n";
            exit(0);
        }
        $lock->release();
        exit(1);
    }
    foreach (range(1, 20) as $attempt) {
        app(MessagePersistenceService::class)->store($thread, [
            'id' => 'concurrent-provider', 'messageid' => 'concurrent-whatsapp', 'track_id' => 'concurrent-track',
            'text' => 'concurrency fixture', 'fromMe' => true, 'status' => $attempt % 2 ? 'read' : 'delivered',
        ]);
    }
    exit(0);
}

$processes = [];
try {
    Artisan::call('migrate', ['--force' => true]);
    $user = User::factory()->create();
    $workspace = $user->fresh()->currentWorkspace;
    $connection = UazapiConnection::factory()->create(['workspace_id' => $workspace->id]);
    $contact = Contact::factory()->create(['workspace_id' => $workspace->id]);
    $thread = Thread::factory()->create(['workspace_id' => $workspace->id, 'uazapi_connection_id' => $connection->id, 'contact_id' => $contact->id, 'external_chat_id' => '5511998765432@s.whatsapp.net']);
    $at = now()->toDateTimeString();
    foreach (range(0, 19) as $batch) {
        $rows = [];
        foreach (range(1, 500) as $offset) {
            $rows[] = ['workspace_id' => $workspace->id, 'thread_id' => $thread->id, 'uazapi_connection_id' => $connection->id,
                'external_message_id' => 'fixture-'.($batch * 500 + $offset), 'direction' => 'inbound', 'message_type' => 'text',
                'lifecycle_status' => 'sent', 'body' => 'performance fixture', 'sent_at' => $at, 'created_at' => $at, 'updated_at' => $at];
        }
        Message::insert($rows);
    }
    $history = app(ChatHistory::class);
    $cursor = $history->page($thread)['next_cursor'];
    $queries = 0;
    DB::listen(function () use (&$queries) {
        $queries++;
    });
    $measure = function (callable $action) use (&$queries): array {
        $samples = [];
        $queries = 0;
        foreach (range(1, 100) as $_) {
            $start = hrtime(true);
            $action();
            $samples[] = (hrtime(true) - $start) / 1e6;
        }
        sort($samples);

        return ['p50_ms' => round($samples[49], 2), 'p95_ms' => round($samples[94], 2), 'queries_per_request' => $queries / 100];
    };
    $request = Request::create('/', 'GET');
    $request->setUserResolver(fn () => $user);
    $request->headers->set('Accept', 'application/json');
    $client = app(UazapiClient::class);
    $controller = app(UazapiChatController::class);
    $report = ['rows' => Message::count(), 'samples' => 100,
        'local_open_controller' => $measure(fn () => $controller->history($request, $workspace, $thread, $client)),
        'local_older_page' => $measure(fn () => $history->page($thread, $cursor))];
    $baselinePath = $argv[1] ?? null;
    if ($baselinePath && is_file($baselinePath)) {
        $source = file_get_contents($baselinePath);
        eval(str_replace(['<?php', 'class UazapiChatController'], ['', 'class PreviousUazapiChatController'], $source));
        Http::fake(['*/message/find' => Http::response(['messages' => array_map(fn ($id) => [
            'id' => 'legacy-'.$id, 'chatid' => $thread->external_chat_id, 'messageType' => 'text', 'text' => 'performance fixture', 'messageTimestamp' => now()->getTimestampMs(),
        ], range(1, 100))])]);
        $previous = new PreviousUazapiChatController;
        $report['previous_controller_mock_provider'] = $measure(fn () => $previous->history($request, $workspace, $thread, $client));
        $report['previous_provider_calls'] = count(Http::recorded());
    }
    $held = Cache::lock('cross-process-lease', 20);
    $held->get();
    $blocked = new Process([PHP_BINARY, __FILE__, 'child', $schema, (string) $thread->id, 'lease']);
    $blocked->run();
    if (trim($blocked->getOutput()) !== 'blocked') {
        throw new RuntimeException('Redis lock not visible in another process.');
    }
    $held->release();
    // Let four independent writers contend for the same PostgreSQL identity lock.
    foreach (range(1, 4) as $_) {
        $process = new Process([PHP_BINARY, __FILE__, 'child', $schema, (string) $thread->id]);
        $process->setInput("release\n")->setTimeout(30)->start();
        $processes[] = $process;
    }
    foreach ($processes as $process) {
        $process->wait();
        if (! $process->isSuccessful()) {
            throw new RuntimeException('Concurrent writer failed.');
        }
    }
    $messages = Message::where('track_id', 'concurrent-track')->get();
    if ($messages->count() !== 1 || $messages->first()->lifecycle_status !== 'read') {
        throw new RuntimeException('Concurrent identity or receipt order failed.');
    }
    $report['concurrent_writers'] = 4;
    $report['concurrent_upserts'] = 80;
    $report['concurrent_message_rows'] = $messages->count();
    $report['redis_cross_process_lock'] = 'passed';
    $report['peak_memory_mb'] = round(memory_get_peak_usage(true) / 1048576, 2);
    $report['scope'] = 'Local controller/read benchmark, isolated PostgreSQL schema, fake provider without network latency; not representative production load.';
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n";
} finally {
    foreach ($processes as $process) {
        if ($process->isRunning()) {
            $process->stop();
        }
    }
    Cache::forget('cross-process-lease');
    DB::statement('DROP SCHEMA "'.$schema.'" CASCADE');
}
