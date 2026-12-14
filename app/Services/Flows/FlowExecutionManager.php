<?php

namespace App\Services\Flows;

use App\Events\AutomationContextChanged;
use App\Jobs\ProcessFlowExecution;
use App\Jobs\StopFlowPresence;
use App\Models\AutomationContext;
use App\Models\Contact;
use App\Models\ExternalWebhook;
use App\Models\Flow;
use App\Models\FlowExecution;
use App\Models\FlowVersion;
use App\Models\Thread;
use App\Models\UazapiConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class FlowExecutionManager
{
    public const ACTIVE = ['running', 'waiting_reply', 'waiting_ai', 'waiting_menu'];

    public function locked(int $workspaceId, int $connectionId, int $contactId, callable $callback): mixed
    {
        return DB::transaction(function () use ($workspaceId, $connectionId, $contactId, $callback) {
            Contact::where('workspace_id', $workspaceId)->whereKey($contactId)->lockForUpdate()->firstOrFail();
            UazapiConnection::where('workspace_id', $workspaceId)->whereKey($connectionId)->firstOrFail();
            $context = AutomationContext::firstOrCreate([
                'workspace_id' => $workspaceId, 'uazapi_connection_id' => $connectionId, 'contact_id' => $contactId,
            ]);
            $context = AutomationContext::whereKey($context->id)->lockForUpdate()->firstOrFail();
            // Adopt executions created before this module was installed. Never silently choose between duplicates.
            $active = FlowExecution::where('workspace_id', $workspaceId)->where('uazapi_connection_id', $connectionId)
                ->where('contact_id', $contactId)->whereIn('status', self::ACTIVE)->lockForUpdate()->get();
            abort_if($active->count() > 1, 409, 'Existem execuções concorrentes legadas para este contato. Revise antes de continuar.');
            $activeId = $active->first()?->id;
            if ($context->active_execution_id !== $activeId) {
                $context->update(['active_execution_id' => $activeId]);
            }

            return $callback($context);
        }, 3);
    }

    /** Authorization belongs to the execution and must still be enabled on its webhook. */
    public function allowsHumanService(int $workspaceId, array $origin): bool
    {
        return ($origin['allow_during_human_service'] ?? false) === true
            && ! empty($origin['external_webhook_id'])
            && ExternalWebhook::where('workspace_id', $workspaceId)->whereKey($origin['external_webhook_id'])
                ->where('status', 'active')->where('allow_during_human_service', true)->exists();
    }

    public function pauseBlockers(int $workspaceId, int $connectionId, int $contactId, array $origin = []): array
    {
        $reasons = DB::table('automation_pauses')->where('workspace_id', $workspaceId)
            ->where('uazapi_connection_id', $connectionId)->where('contact_id', $contactId)
            ->whereNull('released_at')->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->pluck('reason')->all();
        if (Thread::where('workspace_id', $workspaceId)->where('uazapi_connection_id', $connectionId)
            ->where('contact_id', $contactId)->whereIn('status', ['open', 'in_progress'])->whereNotNull('human_opened_at')->exists()) {
            $reasons[] = 'human';
        }
        if (in_array('human', $reasons, true) && $this->allowsHumanService($workspaceId, $origin)) {
            $reasons = array_diff($reasons, ['human']);
        }

        return array_values(array_unique($reasons));
    }

    public function blockers(AutomationContext $context, array $origin = []): array
    {
        return array_merge($context->active_execution_id ? ['flow'] : [],
            $this->pauseBlockers($context->workspace_id, $context->uazapi_connection_id, $context->contact_id, $origin));
    }

    public function start(FlowVersion $version, int $contactId, int $threadId, UazapiConnection $connection, string $source, int $depth = 0, array $origin = []): ?FlowExecution
    {
        return $this->locked($connection->workspace_id, $connection->id, $contactId, function (AutomationContext $context) use ($version, $threadId, $source, $depth, $origin) {
            abort_unless($version->workspace_id === $context->workspace_id, 404);
            Thread::where('workspace_id', $context->workspace_id)->where('contact_id', $context->contact_id)
                ->where('uazapi_connection_id', $context->uazapi_connection_id)->whereKey($threadId)->firstOrFail();
            if ($this->blockers($context, $source === 'webhook' ? $origin : []) !== []) {
                return null;
            }
            $execution = $this->create($context, $version, $threadId, $source, $depth, $origin);
            if ($source !== 'sequence') {
                $this->changed($context);
            }

            return $execution;
        });
    }

    private function create(AutomationContext $context, FlowVersion $version, int $threadId, string $source, int $depth, array $origin): ?FlowExecution
    {
        $flow = Flow::where('workspace_id', $context->workspace_id)->whereKey($version->flow_id)->lockForUpdate()->first();
        if (! $flow?->is_active || ! $flow->published_version_id) {
            return null;
        }
        $version = FlowVersion::whereKey($flow->published_version_id)->where('flow_id', $flow->id)->firstOrFail();
        $start = collect($version->graph['nodes'])->firstWhere('type', 'start');
        abort_unless($start, 422, 'O fluxo publicado não possui início.');
        $execution = FlowExecution::create([
            'workspace_id' => $context->workspace_id, 'flow_id' => $version->flow_id, 'flow_version_id' => $version->id,
            'contact_id' => $context->contact_id, 'thread_id' => $threadId, 'uazapi_connection_id' => $context->uazapi_connection_id,
            'status' => 'running', 'trigger_source' => $source, 'current_node_id' => $start['id'],
            'context' => ['depth' => $depth] + array_intersect_key($origin, array_flip(['external_webhook_id', 'allow_during_human_service'])) + (($origin['campaign_origin'] ?? isset($origin['campaign_lead_id'])) ? ['campaign_origin' => true] : []), 'started_at' => now(),
            'campaign_lead_id' => $origin['campaign_lead_id'] ?? null,
            'sequence_enrollment_id' => $origin['sequence_enrollment_id'] ?? null,
            'sequence_step_id' => $origin['sequence_step_id'] ?? null, 'continued_from_id' => $origin['continued_from_id'] ?? null,
        ]);
        $context->update(['active_execution_id' => $execution->id]);
        DB::table('flow_events')->insert([
            'workspace_id' => $context->workspace_id, 'flow_execution_id' => $execution->id, 'event_type' => 'started',
            'node_id' => $start['id'], 'metadata' => json_encode(['source' => $source, 'version' => $version->version]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        ProcessFlowExecution::dispatch($execution->id)->afterCommit();

        return $execution;
    }

    public function finish(FlowExecution $execution, string $status, ?string $error, string $reason, callable $cleanup): void
    {
        $this->locked($execution->workspace_id, $execution->uazapi_connection_id, $execution->contact_id, function (AutomationContext $context) use ($execution, $status, $error, $reason, $cleanup) {
            $execution->refresh();
            if (! in_array($execution->status, self::ACTIVE, true)) {
                return;
            }
            $execution->update(['status' => $status, 'finished_at' => now(), 'error_message' => $error, 'terminal_reason' => $reason]);
            $cleanup();
            if ($webhookId = $execution->context['external_webhook_id'] ?? null) {
                Log::info('Webhook flow finished.', ['webhook_id' => $webhookId, 'execution_id' => $execution->id,
                    'contact_id' => $execution->contact_id, 'workspace_id' => $execution->workspace_id, 'status' => $status, 'reason' => $reason]);
            }
            StopFlowPresence::dispatch($execution->id)->afterCommit();
            $context->update(['active_execution_id' => null]);
            $this->changed($context);
        });
    }

    public function handoff(FlowExecution $execution, FlowVersion $target): void
    {
        $this->locked($execution->workspace_id, $execution->uazapi_connection_id, $execution->contact_id, function (AutomationContext $context) use ($execution, $target) {
            $execution->refresh();
            if ($execution->status !== 'running' || $context->active_execution_id !== $execution->id) {
                return;
            }
            abort_unless($target->workspace_id === $execution->workspace_id, 404);
            $next = $this->create($context, $target, $execution->thread_id, 'flow_jump', ((int) ($execution->context['depth'] ?? 0)) + 1, [
                ...array_intersect_key($execution->context ?? [], array_flip(['external_webhook_id', 'allow_during_human_service'])),
                'campaign_origin' => (bool) ($execution->context['campaign_origin'] ?? false),
                'sequence_enrollment_id' => $execution->sequence_enrollment_id,
                'sequence_step_id' => $execution->sequence_step_id, 'continued_from_id' => $execution->id,
            ]);
            if (! $next) {
                app(FlowRuntime::class)->finish($execution, 'interrupted', 'Fluxo de destino inativo.', 'target_flow_inactive');

                return;
            }
            $execution->update(['status' => 'completed', 'finished_at' => now(), 'terminal_reason' => 'flow_jump']);
            if ($execution->sequence_enrollment_id) {
                DB::table('sequence_enrollments')->where('id', $execution->sequence_enrollment_id)
                    ->where('current_step_execution_id', $execution->id)->update(['current_step_execution_id' => $next->id, 'updated_at' => now()]);
            }
            DB::table('flow_events')->insert([
                'workspace_id' => $execution->workspace_id, 'flow_execution_id' => $execution->id, 'event_type' => 'flow_jump',
                'node_id' => $execution->current_node_id, 'metadata' => json_encode(['next_execution_id' => $next->id]),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        });
    }

    public function changed(AutomationContext $context): void
    {
        event(new AutomationContextChanged($context));
    }
}
