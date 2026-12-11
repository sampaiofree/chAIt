<?php

// Local handler benchmark with real commits, isolated PostgreSQL and no HTTP.
use App\Jobs\ProcessFlowExecution;
use App\Models\Contact;
use App\Models\FlowAsset;
use App\Models\FlowExecution;
use App\Models\Thread;
use App\Models\UazapiConnection;
use App\Models\User;
use App\Services\Flows\FlowAssetCleanup;
use App\Services\Flows\FlowRuntime;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

require __DIR__.'/../../vendor/autoload.php';
Dotenv\Dotenv::createImmutable(dirname(__DIR__, 2), '.env.testing')->safeLoad();
putenv('APP_ENV=testing');
$_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'testing';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing') || config('database.default') !== 'pgsql'
    || config('database.connections.pgsql.database') !== 'chait_test'
    || config('database.connections.pgsql.url')) {
    throw new RuntimeException('Requires .env.testing, PostgreSQL chait_test and an empty DB_URL.');
}
$samples = filter_var($argv[1] ?? 100, FILTER_VALIDATE_INT);
if ($samples === false || $samples < 20 || $samples > 1000) {
    throw new RuntimeException('Use 20 to 1000 samples per scenario.');
}
$schema = 'chait_asset_bench_'.bin2hex(random_bytes(12));
$disk = 'asset-benchmark';
$root = sys_get_temp_dir().'/'.$schema;
config([
    'cache.default' => 'array', 'queue.default' => 'sync', 'broadcasting.default' => 'null',
    'filesystems.disks.'.$disk => ['driver' => 'local', 'root' => $root, 'throw' => true],
]);
Queue::fake();
Http::preventStrayRequests();
if (DB::selectOne('select current_database() as name')->name !== 'chait_test') {
    throw new RuntimeException('Database isolation check failed.');
}
DB::statement('CREATE SCHEMA "'.$schema.'"');
config(['database.connections.pgsql.search_path' => $schema]);
DB::purge('pgsql');

function assetBenchmarkPercentile(array $values, float $percentile): float
{
    sort($values);

    return round($values[(int) ceil(count($values) * $percentile) - 1], 4);
}

function assetBenchmarkCpuMs(array $usage): float
{
    return ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1000
        + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) / 1000;
}

try {
    if (Artisan::call('migrate', ['--force' => true]) !== 0) {
        throw new RuntimeException('Isolated migrations failed.');
    }
    $user = User::factory()->create();
    $workspace = $user->fresh()->currentWorkspace;
    $connection = UazapiConnection::factory()->create(['workspace_id' => $workspace->id]);
    $contact = Contact::factory()->create(['workspace_id' => $workspace->id]);
    $thread = Thread::factory()->create([
        'workspace_id' => $workspace->id, 'contact_id' => $contact->id,
        'uazapi_connection_id' => $connection->id, 'status' => 'bot',
        'human_opened_at' => null, 'assigned_to_user_id' => null,
    ]);
    $field = $workspace->contactCustomFields()->create(['name' => 'Benchmark', 'type' => 'text']);
    $graph = ['schema_version' => 2, 'nodes' => [
        ['id' => 'start', 'type' => 'start', 'data' => []],
        ['id' => 'wait', 'type' => 'wait_reply', 'data' => ['field_id' => $field->id, 'timeout_seconds' => 300]],
    ], 'edges' => [['source' => 'start', 'sourceHandle' => 'next', 'target' => 'wait']]];
    $flow = $workspace->flows()->create(['name' => 'Asset benchmark', 'graph' => $graph]);
    $version = $flow->versions()->create([
        'workspace_id' => $workspace->id, 'version' => 1, 'graph' => $graph, 'published_at' => now(),
    ]);
    $flow->update(['is_active' => true, 'published_version_id' => $version->id]);
    $attributes = [
        'workspace_id' => $workspace->id, 'flow_id' => $flow->id, 'flow_version_id' => $version->id,
        'contact_id' => $contact->id, 'thread_id' => $thread->id, 'uazapi_connection_id' => $connection->id,
        'status' => 'running', 'trigger_source' => 'benchmark', 'current_node_id' => 'start',
        'context' => [], 'started_at' => now(),
    ];
    $execution = FlowExecution::create($attributes);
    $job = new ProcessFlowExecution($execution->id);
    $runtime = app(FlowRuntime::class);
    $recording = false;
    $queries = 0;
    $sqlMs = 0.0;
    DB::listen(function ($query) use (&$recording, &$queries, &$sqlMs) {
        if ($recording) {
            $queries++;
            $sqlMs += $query->time;
        }
    });
    $makeAssets = function (int $count) use ($workspace, $flow, $disk): array {
        $ids = [];
        for ($index = 0; $index < $count; $index++) {
            $path = 'fixture-'.bin2hex(random_bytes(8)).'.txt';
            Storage::disk($disk)->put($path, 'synthetic asset');
            $asset = FlowAsset::create([
                'workspace_id' => $workspace->id, 'flow_id' => $flow->id, 'disk' => $disk,
                'path' => $path, 'original_name' => 'fixture.txt', 'mime_type' => 'text/plain', 'size' => 15,
            ]);
            // Insert fixtures directly: request() would run cleanup before the measurement.
            DB::table('flow_asset_deletions')->insert([
                'asset_id' => $asset->id, 'workspace_id' => $workspace->id, 'flow_id' => $flow->id,
                'disk' => $disk, 'path' => $path, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $ids[] = $asset->id;
        }

        return $ids;
    };
    $report = [
        'recorded_at' => now('America/Sao_Paulo')->toIso8601String(),
        'model_sha256' => hash_file('sha256', (new ReflectionClass(FlowExecution::class))->getFileName()),
        'runtime_sha256' => hash_file('sha256', app_path('Services/Flows/FlowRuntime.php')),
        'cleanup_sha256' => hash_file('sha256', app_path('Services/Flows/FlowAssetCleanup.php')),
        'benchmark_sha256' => hash_file('sha256', __FILE__),
        'php' => PHP_VERSION,
        'postgresql' => DB::selectOne('show server_version')->server_version,
        'scope' => 'Local ProcessFlowExecution::handle only, start -> waiting_reply; real commits; isolated chait_test schema; no HTTP, queue wait or intentional block delays; not a production load test.',
        'samples_per_scenario' => $samples, 'warmup_per_scenario' => 10,
        'postgresql_lock_wait_ms' => null,
        'lock_wait_note' => 'No concurrent contenders; production lock wait requires a separate observation.',
        'scenarios' => [],
    ];
    foreach (['no_pending', '10_protected_assets', '10_deletable_assets'] as $scenario) {
        $holder = null;
        $ids = [];
        if ($scenario === '10_protected_assets') {
            $ids = $makeAssets(10);
            $old = $flow->versions()->create([
                'workspace_id' => $workspace->id, 'version' => 2,
                'graph' => ['nodes' => array_map(fn ($id) => ['data' => ['asset_id' => $id]], $ids)],
                'published_at' => now(),
            ]);
            $otherContact = Contact::factory()->create(['workspace_id' => $workspace->id]);
            $holder = FlowExecution::create(array_replace($attributes, [
                'contact_id' => $otherContact->id, 'flow_version_id' => $old->id, 'status' => 'waiting_reply',
            ]));
        }
        $rows = [];
        for ($index = -10; $index < $samples; $index++) {
            Queue::fake();
            DB::table('flow_waits')->where('flow_execution_id', $execution->id)->delete();
            DB::table('flow_executions')->where('id', $execution->id)->update([
                'status' => 'running', 'current_node_id' => 'start', 'context' => '{}',
            ]);
            if ($scenario === '10_deletable_assets') {
                app(FlowAssetCleanup::class)->run($flow->id);
                $ids = $makeAssets(10);
            }
            gc_collect_cycles();
            memory_reset_peak_usage();
            $memory = memory_get_usage(false);
            $cpu = assetBenchmarkCpuMs(getrusage());
            $queries = 0;
            $sqlMs = 0.0;
            $recording = true;
            $start = hrtime(true);
            try {
                $job->handle($runtime);
            } finally {
                $wallMs = (hrtime(true) - $start) / 1e6;
                $recording = false;
            }
            $row = [
                'wall_ms' => $wallMs, 'sql_queries' => $queries, 'sql_ms' => $sqlMs,
                'cpu_ms' => assetBenchmarkCpuMs(getrusage()) - $cpu,
                'peak_php_mb' => memory_get_peak_usage(false) / 1048576,
                'peak_increment_kb' => (memory_get_peak_usage(false) - $memory) / 1024,
            ];
            if ($execution->fresh()->status !== 'waiting_reply') {
                throw new RuntimeException('The measured execution did not reach waiting_reply.');
            }
            if ($scenario === '10_protected_assets'
                && FlowAsset::whereIn('id', $ids)->count() !== 10) {
                throw new RuntimeException('An active execution lost its media.');
            }
            if ($index >= 0) {
                $rows[] = $row;
            }
        }
        $summary = [];
        foreach (array_keys($rows[0]) as $metric) {
            $values = array_column($rows, $metric);
            $summary[$metric] = [
                'p50' => assetBenchmarkPercentile($values, 0.5),
                'p95' => assetBenchmarkPercentile($values, 0.95),
                'mean' => round(array_sum($values) / count($values), 4),
            ];
        }
        $summary['handler_occupancy_total_ms'] = round(array_sum(array_column($rows, 'wall_ms')), 4);
        $summary['pending_deletions_after_handler'] = DB::table('flow_asset_deletions')->count();
        $report['scenarios'][$scenario] = $summary;
        // Cleanup is outside the timed handler in both versions.
        if ($holder) {
            DB::table('flow_executions')->where('id', $holder->id)->update(['status' => 'completed']);
        }
        Artisan::call('flows:cleanup-assets');
        if (DB::table('flow_asset_deletions')->exists() || FlowAsset::whereIn('id', $ids)->exists()) {
            throw new RuntimeException('The scheduled cleanup command failed to release eligible assets.');
        }
    }
    Http::assertNothingSent();
    $report['cleanup_command_after_each_scenario'] = 'passed';
    $report['http_calls'] = 0;
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
} finally {
    DB::statement('DROP SCHEMA "'.$schema.'" CASCADE');
    File::deleteDirectory($root);
}
