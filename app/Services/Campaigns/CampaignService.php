<?php

namespace App\Services\Campaigns;

use App\Enums\WorkspaceRole;
use App\Models\Campaign;
use App\Models\Flow;
use App\Models\User;
use App\Models\Workspace;
use App\Services\AuditLogService;
use App\Services\Contacts\LeadFilterService;
use App\Services\FlowAssistant\DraftSessionService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class CampaignService
{
    public function authorize(User $user, Workspace $workspace): void
    {
        abort_unless($user->canAccessWorkspace($workspace, WorkspaceRole::Admin), 403);
    }

    public function assertFlowAvailable(Flow $flow): void
    {
        abort_if(Campaign::where('workspace_id', $flow->workspace_id)->where('flow_id', $flow->id)->whereNotIn('status', Campaign::TERMINAL)->exists(), 409, 'Este fluxo está bloqueado por uma campanha ativa. Conclua, cancele ou exclua a campanha antes de alterá-lo.');
    }

    public function confirm(Workspace $workspace, User $user, array $input): Campaign
    {
        $this->authorize($user, $workspace);
        $data = Validator::make($input, [
            'name' => 'required|string|max:120', 'flow_id' => 'required|integer', 'confirmation_key' => 'required|uuid',
            'filters' => 'required|array', 'interval_min_seconds' => 'required|integer|min:1|max:'.config('campaigns.max_interval_seconds'),
            'interval_max_seconds' => 'required|integer|gte:interval_min_seconds|max:'.config('campaigns.max_interval_seconds'),
            'window_start' => 'required|date_format:H:i', 'window_end' => 'required|date_format:H:i|after:window_start',
            'interrupt_active_flow' => 'required|boolean', 'scheduled_at' => 'nullable|date_format:Y-m-d\TH:i',
            'confirm_audience' => 'required|accepted', 'confirm_all' => 'sometimes|boolean',
        ])->validate();
        $data['filters'] = app(LeadFilterService::class)->validate($workspace, $data['filters']);
        if (! trim($data['name'])) {
            throw ValidationException::withMessages(['name' => 'Informe o nome da campanha.']);
        }
        $f = $data['filters'];
        $all = empty($f['search']) && empty($f['tag_ids']) && empty($f['untagged']) && ($f['attendance'] ?? 'all') === 'all' && ($f['window_24h'] ?? 'all') === 'all' && empty($f['from']) && empty($f['to']) && empty($f['criteria']);
        if ($all && empty($data['confirm_all'])) {
            throw ValidationException::withMessages(['confirm_all' => 'Confirme explicitamente a seleção de toda a base.']);
        }
        $hash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($workspace, $user, $data, $hash) {
            Workspace::whereKey($workspace->id)->lockForUpdate()->firstOrFail();
            if ($existing = Campaign::where('workspace_id', $workspace->id)->where('confirmation_key', $data['confirmation_key'])->first()) {
                abort_unless(hash_equals($existing->configuration_hash, $hash), 409, 'Chave de confirmação utilizada com outra configuração.');

                return $existing;
            }
            $flow = Flow::where('workspace_id', $workspace->id)->whereKey($data['flow_id'])->lockForUpdate()->firstOrFail();
            abort_unless($flow->is_active && $flow->published_version_id, 422, 'Selecione um fluxo publicado e ativo.');
            abort_if(DB::table('flow_edit_locks')->where('flow_id', $flow->id)->where('expires_at', '>', now())->exists(), 409, 'Encerre a edição do fluxo antes de confirmar a campanha.');
            abort_if(app(DraftSessionService::class)->current($flow), 409, 'Salve ou descarte o rascunho do fluxo antes de confirmar.');
            $scheduled = ! empty($data['scheduled_at']) ? Carbon::createFromFormat('!Y-m-d\TH:i', $data['scheduled_at'], $workspace->timezone ?: 'UTC')->utc() : now();
            if (! empty($data['scheduled_at']) && $scheduled->lte(now())) {
                throw ValidationException::withMessages(['scheduled_at' => 'Escolha uma data e hora futuras no fuso do workspace.']);
            }
            $campaign = Campaign::create(collect($data)->except(['confirm_all', 'confirm_audience', 'scheduled_at'])->all() + [
                'workspace_id' => $workspace->id, 'created_by' => $user->id, 'flow_version_id' => $flow->published_version_id,
                'timezone' => $workspace->timezone ?: 'UTC', 'scheduled_at' => $scheduled, 'confirmed_at' => now(),
                'configuration_hash' => $hash, 'status' => $scheduled->gt(now()) ? 'scheduled' : 'queued',
            ]);
            // One INSERT SELECT statement freezes the audience at a single database snapshot.
            $audience = app(LeadFilterService::class)->query($workspace, $data['filters'])->orderBy('contacts.id')
                ->selectRaw('? as campaign_id, contacts.id as lead_id, ? as status, ? as created_at, ? as updated_at', [$campaign->id, 'pending', now(), now()]);
            DB::table('campaign_leads')->insertUsing(['campaign_id', 'lead_id', 'status', 'created_at', 'updated_at'], $audience->toBase());
            if (! $campaign->leads()->exists()) {
                throw ValidationException::withMessages(['filters' => 'O público selecionado está vazio.']);
            }
            app(AuditLogService::class)->record($workspace, 'campaign.confirmed', $user, $campaign, payload: ['total' => $campaign->leads()->count(), 'flow_id' => $flow->id]);

            return $campaign;
        }, 3);
    }

    public function control(Workspace $workspace, User $user, int $id, string $action): Campaign
    {
        abort_unless(in_array($action, ['pause', 'resume', 'cancel', 'delete'], true), 404);
        $this->authorize($user, $workspace);

        return DB::transaction(function () use ($workspace, $user, $id, $action) {
            Workspace::whereKey($workspace->id)->lockForUpdate()->firstOrFail();
            $c = Campaign::where('workspace_id', $workspace->id)->whereKey($id)->lockForUpdate()->firstOrFail();
            abort_if(in_array($c->status, Campaign::TERMINAL, true) && $action !== 'delete', 409, 'Campanha encerrada.');
            if ($action === 'pause') {
                abort_if($c->status === 'paused', 409);
                $c->update(['status' => 'paused', 'paused_at' => now()]);
            } elseif ($action === 'resume') {
                abort_unless(in_array($c->status, ['paused', 'blocked'], true), 409);
                $c->update(['status' => $c->owns_slot ? 'running' : 'queued', 'paused_at' => null, 'operational_attempts' => 0, 'blocked_reason' => null]);
            } else {
                if (! in_array($c->status, Campaign::TERMINAL, true)) {
                    $c->leads()->where('status', 'pending')->update(['status' => 'cancelled', 'reason_code' => 'campaign_cancelled', 'processed_at' => now()]);
                    $c->update(['status' => 'cancelled', 'owns_slot' => false, 'finished_at' => now()]);
                }
                if ($action === 'delete') {
                    $c->update(['archived_at' => now()]);
                }
            }
            app(AuditLogService::class)->record($workspace, 'campaign.'.$action, $user, $c);

            return $c;
        }, 3);
    }
}
