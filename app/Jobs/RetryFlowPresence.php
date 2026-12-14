<?php

namespace App\Jobs;

use App\Models\FlowExecution;
use App\Services\Flows\FlowPresence;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class RetryFlowPresence implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 5;

    public function __construct(public int $executionId, public string $token)
    {
        $this->onQueue('automations');
    }

    public function handle(FlowPresence $presence): void
    {
        if ($execution = FlowExecution::find($this->executionId)) {
            $presence->retry($execution, $this->token);
        }
    }
}
