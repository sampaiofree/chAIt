<?php

namespace App\Jobs;

use App\Models\FlowExecution;
use App\Services\Flows\FlowPresence;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class StopFlowPresence implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 5;

    public function __construct(public int $executionId, public ?string $token = null)
    {
        $this->onQueue('automations');
    }

    public function handle(FlowPresence $presence): void
    {
        $execution = FlowExecution::find($this->executionId);
        if ($execution) {
            if ($this->token !== null) {
                $presence->end($execution, $this->token, onlyExpired: true);
            } else {
                $presence->stopInvalid($execution);
            }
        }
    }
}
