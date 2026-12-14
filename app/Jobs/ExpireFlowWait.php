<?php

namespace App\Jobs;

use App\Models\Contact;
use App\Models\FlowExecution;
use App\Models\FlowMessageBatch;
use App\Services\Flows\FlowMessageGrouping;
use App\Services\Flows\FlowRuntime;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\DB;

class ExpireFlowWait implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public int $waitId)
    {
        $this->onQueue('automations');
    }

    public function handle(): void
    {
        $executionId = DB::transaction(function (): ?int {
            $executionId = DB::table('flow_waits')->where('id', $this->waitId)->value('flow_execution_id');
            if (! $executionId) {
                return null;
            }
            $contactId = FlowExecution::whereKey($executionId)->value('contact_id');
            Contact::whereKey($contactId)->lockForUpdate()->first();
            $execution = FlowExecution::query()->whereKey($executionId)->lockForUpdate()->first();
            if (! $execution || $execution->status !== 'waiting_reply') {
                return null;
            }
            $wait = DB::table('flow_waits')->where('id', $this->waitId)->lockForUpdate()->first();
            if (! $wait || $wait->status !== 'waiting' || now()->lt($wait->expires_at)) {
                return null;
            }
            if (! app(FlowRuntime::class)->canSend($execution)) {
                app(FlowRuntime::class)->finish($execution, 'interrupted', 'Automação pausada.');

                return null;
            }
            $grouping = app(FlowMessageGrouping::class);
            $batch = FlowMessageBatch::where('flow_wait_id', $wait->id)->first();
            if ($batch) {
                $grouping->dispatch($batch);

                return null;
            }
            if ($grouping->pendingInbound($execution, $wait->expires_at, $wait->created_at)) {
                if (! (app('queue')->connection() instanceof SyncQueue)) {
                    self::dispatch($this->waitId)->delay(1)->afterCommit();
                }

                return null;
            }
            DB::table('flow_waits')->where('id', $wait->id)->update(['status' => 'timed_out', 'completed_at' => now(), 'updated_at' => now()]);
            $context = $execution->context ?? [];
            $context['resume_handle'] = 'not_replied';
            $execution->forceFill(['status' => 'running', 'context' => $context])->save();

            return $execution->id;
        });
        if ($executionId) {
            ProcessFlowExecution::dispatch($executionId)->afterCommit();
        }
    }
}
