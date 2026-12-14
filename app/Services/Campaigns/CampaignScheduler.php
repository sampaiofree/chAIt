<?php

namespace App\Services\Campaigns;

use App\Jobs\ProcessCampaign;
use App\Jobs\ProcessFlowExecution;
use App\Models\Campaign;
use App\Models\Contact;
use App\Models\Flow;
use App\Models\FlowExecution;
use App\Models\Thread;
use App\Models\UazapiConnection;
use App\Models\Workspace;
use App\Services\Chat\ChatProjection;
use App\Services\Contacts\LeadFilterService;
use App\Services\Flows\FlowExecutionManager;
use App\Services\Flows\FlowRuntime;
use Illuminate\Support\Facades\DB;

class CampaignScheduler
{
    public function tick(): int
    {
        $count = 0;
        Campaign::whereNotIn('status', Campaign::TERMINAL)->where('operational_attempts', '<', 3)->where('scheduled_at', '<=', now())->where(fn ($q) => $q->whereNull('next_dispatch_at')->orWhere('next_dispatch_at', '<=', now()))->select('workspace_id')->distinct()->get()->each(function ($c) use (&$count) {
            ProcessCampaign::dispatch($c->workspace_id);
            $count++;
        });
        // Recover loss of the post-commit queue notification without creating a new execution.
        FlowExecution::where('trigger_source', 'campaign')->where('status', 'running')->where('updated_at', '<', now()->subMinute())
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('flow_events')->whereColumn('flow_events.flow_execution_id', 'flow_executions.id')->where('event_type', '!=', 'started'))
            ->eachById(fn ($e) => ProcessFlowExecution::dispatch($e->id));

        return $count;
    }

    public function execute(int $workspaceId): void
    {
        $attemptCampaignId = null;
        try {
            DB::transaction(function () use ($workspaceId, &$attemptCampaignId) {
                $workspace = Workspace::whereKey($workspaceId)->lockForUpdate()->first();
                if (! $workspace) {
                    return;
                }
                $c = Campaign::where('workspace_id', $workspaceId)->where('owns_slot', true)->whereNotIn('status', Campaign::TERMINAL)->lockForUpdate()->first();
                if (! $c) {
                    // A campaign paused before acquiring the slot does not preempt the current owner.
                    $c = Campaign::where('workspace_id', $workspaceId)->whereNotIn('status', Campaign::TERMINAL)->where('scheduled_at', '<=', now())->orderBy('confirmed_at')->orderBy('id')->lockForUpdate()->first();
                    if (! $c) {
                        return;
                    }
                    $c->update(['owns_slot' => true]);
                }
                $attemptCampaignId = $c->id;
                if ($c->operational_attempts >= 3) {
                    return;
                }
                if ($c->status === 'paused') {
                    return;
                }
                if (! $c->leads()->where('status', 'pending')->exists()) {
                    $this->complete($c);

                    return;
                }
                if (! config('campaigns.enabled')) {
                    $c->update(['status' => 'blocked', 'blocked_reason' => 'activation_required', 'next_dispatch_at' => now()->addMinute()]);

                    return;
                }
                if ($c->next_dispatch_at && $c->next_dispatch_at->gt(now())) {
                    return;
                }
                $local = now()->setTimezone($c->timezone);
                $start = $local->copy()->setTimeFromTimeString($c->window_start);
                $end = $local->copy()->setTimeFromTimeString($c->window_end);
                if ($local->lt($start) || $local->gte($end)) {
                    $next = $local->lt($start) ? $start : $start->addDay();
                    $c->update(['status' => 'waiting_window', 'blocked_reason' => null, 'next_dispatch_at' => $next->utc()]);

                    return;
                }
                $connection = UazapiConnection::where('workspace_id', $workspaceId)->lockForUpdate()->first();
                if (! $connection || $connection->status !== 'connected' || ! filled($connection->instance_token)) {
                    $c->update(['status' => 'blocked', 'blocked_reason' => 'connection_unavailable', 'next_dispatch_at' => now()->addMinute()]);

                    return;
                }
                $flow = Flow::where('workspace_id', $workspaceId)->whereKey($c->flow_id)->first();
                if (! $flow?->is_active || ! $flow->published_version_id || $flow->published_version_id !== $c->flow_version_id) {
                    $c->update(['status' => 'blocked', 'blocked_reason' => 'flow_unavailable', 'next_dispatch_at' => now()->addMinute()]);

                    return;
                }
                $c->update(['status' => 'running', 'blocked_reason' => null, 'started_at' => $c->started_at ?? now()]);
                foreach ($c->leads()->where('status', 'pending')->orderBy('id')->limit(50)->lockForUpdate()->get() as $recipient) {
                    $time = now()->setTimezone($c->timezone)->format('H:i');
                    if ($time < $c->window_start || $time >= $c->window_end) {
                        return;
                    }
                    $contact = Contact::where('workspace_id', $workspaceId)->whereKey($recipient->lead_id)->lockForUpdate()->first();
                    $reason = ! $contact ? 'lead_removed' : (! app(LeadFilterService::class)->query($workspace, $c->filters)->whereKey($contact->id)->exists() ? 'filters_changed' : (! app(CampaignEligibility::class)->hasValidDestination($contact) ? 'invalid_destination' : null));
                    $execution = null;
                    $deferred = false;
                    if (! $reason) {
                        $manager = app(FlowExecutionManager::class);
                        $manager->locked($workspaceId, $connection->id, $contact->id, function ($context) use ($manager, $c, $recipient, $connection, $flow, $contact, &$execution, &$reason, &$deferred) {
                            $blockers = $manager->blockers($context);
                            if (array_diff($blockers, ['flow'])) {
                                $reason = 'automation_paused';

                                return;
                            }
                            if (in_array('flow', $blockers, true) && ! $c->interrupt_active_flow) {
                                $reason = 'active_flow';

                                return;
                            }
                            $thread = Thread::where('workspace_id', $c->workspace_id)->where('uazapi_connection_id', $connection->id)->where('contact_id', $contact->id)->latest('id')->first();
                            $thread ??= app(ChatProjection::class)->sync($connection, ['wa_chatid' => $contact->whatsAppAddress()], null, true);
                            if (! $thread || $thread->contact_id !== $contact->id) {
                                $reason = 'invalid_destination';

                                return;
                            }
                            $time = now()->setTimezone($c->timezone)->format('H:i');
                            if ($time < $c->window_start || $time >= $c->window_end) {
                                $deferred = true;

                                return;
                            }
                            if ($context->active_execution_id) {
                                app(FlowRuntime::class)->finish(FlowExecution::findOrFail($context->active_execution_id), 'interrupted', 'Substituído pela campanha.', 'campaign_replaced');
                            }
                            // Admission and recipient result commit in the same database transaction.
                            $execution = $manager->start($flow->publishedVersion, $contact->id, $thread->id, $connection, 'campaign', 0, ['campaign_lead_id' => $recipient->id]);
                            if (! $execution) {
                                $reason = 'automation_blocked';
                            }
                        });
                    }
                    if ($deferred) {
                        return;
                    }
                    $recipient->update(['status' => $execution ? 'started' : 'skipped', 'reason_code' => $reason, 'execution_id' => $execution?->id, 'attempts' => $recipient->attempts + 1, 'processed_at' => now()]);
                    if ($execution) {
                        $c->update(['next_dispatch_at' => now()->addSeconds(random_int($c->interval_min_seconds, $c->interval_max_seconds))]);
                        break;
                    }
                }
                if (! $c->leads()->where('status', 'pending')->exists()) {
                    $this->complete($c);
                }
            }, 3);
        } catch (\Throwable $error) {
            report($error);
            DB::transaction(function () use ($workspaceId, $attemptCampaignId) {
                if (! $attemptCampaignId) {
                    return;
                }
                Workspace::whereKey($workspaceId)->lockForUpdate()->first();
                $c = Campaign::where('workspace_id', $workspaceId)->whereKey($attemptCampaignId)->whereNotIn('status', Campaign::TERMINAL)->lockForUpdate()->first();
                if (Campaign::where('workspace_id', $workspaceId)->where('owns_slot', true)->where('id', '!=', $attemptCampaignId)->exists()) {
                    return;
                }
                if ($c && $c->status !== 'paused') {
                    $c->update(['owns_slot' => true, 'status' => 'blocked', 'blocked_reason' => 'processing_error', 'operational_attempts' => $c->operational_attempts + 1, 'next_dispatch_at' => now()->addSeconds(60 * (2 ** min(3, $c->operational_attempts)))]);
                }
            }, 3);
        }
    }

    private function complete(Campaign $c): void
    {
        $c->update(['status' => 'completed', 'owns_slot' => false, 'finished_at' => now(), 'blocked_reason' => null]);
    }
}
