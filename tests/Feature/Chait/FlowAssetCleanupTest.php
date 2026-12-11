<?php

use App\Models\Contact;
use App\Models\FlowAsset;
use App\Models\FlowExecution;
use App\Models\Thread;
use App\Models\UazapiConnection;
use App\Models\User;
use App\Services\Flows\FlowAssetCleanup;
use App\Services\Flows\FlowExecutionManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    $this->cleanupWorkspace = User::factory()->create()->fresh()->currentWorkspace;
    $this->cleanupFlow = $this->cleanupWorkspace->flows()->create(['name' => 'Cleanup', 'graph' => ['nodes' => []]]);
    Storage::disk('local')->put('flows/test.png', 'image');
    $this->cleanupAsset = FlowAsset::create(['workspace_id' => $this->cleanupWorkspace->id, 'flow_id' => $this->cleanupFlow->id, 'disk' => 'local', 'path' => 'flows/test.png', 'original_name' => 'test.png', 'mime_type' => 'image/png', 'size' => 5]);
});

function cleanupExecutionFixture(string $status): FlowExecution
{
    $workspace = test()->cleanupWorkspace;
    $flow = test()->cleanupFlow;
    $connection = UazapiConnection::factory()->create(['workspace_id' => $workspace->id]);
    $contact = Contact::factory()->create(['workspace_id' => $workspace->id]);
    $thread = Thread::factory()->create([
        'workspace_id' => $workspace->id, 'uazapi_connection_id' => $connection->id, 'contact_id' => $contact->id,
    ]);
    $version = $flow->versions()->create([
        'workspace_id' => $workspace->id, 'version' => 1, 'published_at' => now(),
        'graph' => ['nodes' => [['asset_id' => test()->cleanupAsset->id]]],
    ]);

    return FlowExecution::create([
        'workspace_id' => $workspace->id, 'flow_id' => $flow->id, 'flow_version_id' => $version->id,
        'contact_id' => $contact->id, 'thread_id' => $thread->id, 'uazapi_connection_id' => $connection->id,
        'status' => $status, 'trigger_source' => 'test', 'current_node_id' => 'start',
        'context' => [], 'started_at' => now(),
    ]);
}

test('scheduled cleanup retains media referenced only by an active execution version', function (string $status) {
    cleanupExecutionFixture($status);
    app(FlowAssetCleanup::class)->request($this->cleanupFlow, [$this->cleanupAsset->id]);

    $this->artisan('flows:cleanup-assets')->assertSuccessful();

    expect(Storage::disk('local')->exists('flows/test.png'))->toBeTrue()
        ->and(FlowAsset::find($this->cleanupAsset->id))->not->toBeNull()
        ->and(DB::table('flow_asset_deletions')->count())->toBe(1);
})->with(FlowExecutionManager::ACTIVE);

test('finishing an execution defers media deletion until the cleanup command runs', function () {
    $execution = cleanupExecutionFixture('waiting_reply');
    app(FlowAssetCleanup::class)->request($this->cleanupFlow, [$this->cleanupAsset->id]);

    DB::transaction(fn () => $execution->update(['status' => 'completed', 'finished_at' => now()]));

    expect(Storage::disk('local')->exists('flows/test.png'))->toBeTrue()
        ->and(FlowAsset::find($this->cleanupAsset->id))->not->toBeNull()
        ->and(DB::table('flow_asset_deletions')->count())->toBe(1);

    $this->artisan('flows:cleanup-assets')->assertSuccessful();

    expect(Storage::disk('local')->exists('flows/test.png'))->toBeFalse()
        ->and(FlowAsset::find($this->cleanupAsset->id))->toBeNull()
        ->and(DB::table('flow_asset_deletions')->count())->toBe(0);
});

test('cleanup removes unreferenced files and is idempotent', function () {
    $service = app(FlowAssetCleanup::class);
    $service->request($this->cleanupFlow, [$this->cleanupAsset->id]);
    $service->run();
    $service->run();
    expect(Storage::disk('local')->exists('flows/test.png'))->toBeFalse()
        ->and(FlowAsset::find($this->cleanupAsset->id))->toBeNull()
        ->and(DB::table('flow_asset_deletions')->count())->toBe(0);
});

test('current references retain files but historical references do not', function () {
    $graph = ['nodes' => [['asset_id' => $this->cleanupAsset->id]]];
    $this->cleanupFlow->update(['graph' => $graph]);
    $this->cleanupFlow->versions()->create(['workspace_id' => $this->cleanupWorkspace->id, 'version' => 1, 'graph' => $graph, 'published_at' => now()]);
    $service = app(FlowAssetCleanup::class);
    $service->request($this->cleanupFlow, [$this->cleanupAsset->id]);
    $service->run();
    expect(Storage::disk('local')->exists('flows/test.png'))->toBeTrue();
    $this->cleanupFlow->update(['graph' => ['nodes' => []]]);
    $service->run();
    expect(Storage::disk('local')->exists('flows/test.png'))->toBeFalse();
});

test('deletion requests survive flow deletion and retry storage failures', function () {
    $disk = Mockery::mock(Storage::disk('local'))->makePartial();
    $disk->shouldReceive('delete')->twice()->andReturn(false);
    Storage::set('local', $disk);
    $this->cleanupFlow->delete();
    app(FlowAssetCleanup::class)->run();
    expect(DB::table('flow_asset_deletions')->value('attempts'))->toBe(2)
        ->and(Storage::disk('local')->exists('flows/test.png'))->toBeTrue();
    $disk->shouldReceive('delete')->once()->andReturnUsing(fn ($path) => unlink($disk->path($path)));
    app(FlowAssetCleanup::class)->run();
    expect(Storage::disk('local')->exists('flows/test.png'))->toBeFalse()
        ->and(DB::table('flow_asset_deletions')->count())->toBe(0);
});
