<?php

namespace App\Jobs;

use App\Enums\WorkspaceRole;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Contacts\LeadConversationExport;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Throwable;

class ExportLeadConversations implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    public bool $failOnTimeout = true;

    public function __construct(public int $workspaceId, public int $userId, public string $exportId, public array $filters, public array $period = [])
    {
        $this->onConnection('redis')->onQueue('lead-exports');
    }

    public function handle(LeadConversationExport $export): void
    {
        $key = LeadConversationExport::key($this->workspaceId, $this->userId);
        $state = LeadConversationExport::state($this->workspaceId, $this->userId);
        if (($state['id'] ?? null) !== $this->exportId || $state['status'] !== 'queued') {
            return;
        }
        $workspace = Workspace::findOrFail($this->workspaceId);
        $user = User::findOrFail($this->userId);
        if (! $user->canAccessWorkspace($workspace, WorkspaceRole::Admin)) {
            throw new RuntimeException('Exportação não autorizada.');
        }

        Cache::put($key, [...$state, 'status' => 'processing'], now()->addDay());
        $path = LeadConversationExport::path($this->exportId);
        try {
            $export->write($workspace, $this->filters, $path.'.part', $this->period);
            if (! rename($path.'.part', $path)) {
                throw new RuntimeException('Não foi possível finalizar a exportação.');
            }
            Cache::put($key, [...$state, 'status' => 'ready'], now()->addDay());
        } catch (Throwable $error) {
            File::delete([$path, $path.'.part']);
            throw $error;
        }
    }

    public function failed(Throwable $error): void
    {
        $path = LeadConversationExport::path($this->exportId);
        File::delete([$path, $path.'.part']);
        $key = LeadConversationExport::key($this->workspaceId, $this->userId);
        $state = Cache::get($key, []);
        if (($state['id'] ?? null) === $this->exportId) {
            Cache::put($key, [...$state, 'status' => 'failed'], now()->addDay());
        }
    }
}
