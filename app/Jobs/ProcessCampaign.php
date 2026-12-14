<?php

namespace App\Jobs;

use App\Queue\Middleware\WorkspaceCapacity;
use App\Services\Campaigns\CampaignScheduler;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ProcessCampaign implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 120;

    public function uniqueId(): string
    {
        return (string) $this->workspaceId;
    }

    public function workspaceId(): int
    {
        return $this->workspaceId;
    }

    public int $timeout = 60;

    public function __construct(public int $workspaceId)
    {
        $this->onQueue('automations');
    }

    public function middleware(): array
    {
        return [new WorkspaceCapacity('automations')];
    }

    public function handle(CampaignScheduler $scheduler): void
    {
        $scheduler->execute($this->workspaceId);
    }
}
