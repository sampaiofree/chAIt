<?php

namespace App\Http\Controllers\Workspace;

use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Models\Contact;
use App\Models\Workspace;
use App\Services\AuditLogService;
use App\Services\Campaigns\CampaignService;
use App\Services\Contacts\LeadFilterService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class CampaignController extends Controller
{
    public function index(Request $r, Workspace $workspace, CampaignService $service)
    {
        $service->authorize($r->user(), $workspace);

        return Inertia::render('campaigns/index', [
            'workspace' => $workspace->only('id', 'name', 'timezone'),
            'campaigns' => Campaign::where('workspace_id', $workspace->id)->whereNull('archived_at')->with('flow:id,name')->withCount(['leads', 'leads as processed_count' => fn ($q) => $q->where('status', '!=', 'pending'), 'leads as started_count' => fn ($q) => $q->where('status', 'started')])->latest('id')->paginate(25),
            'flows' => $workspace->flows()->where('is_active', true)->whereNotNull('published_version_id')->orderBy('name')->get(['id', 'name']),
            'catalog' => app(LeadFilterService::class)->catalog($workspace), 'enabled' => (bool) config('campaigns.enabled'),
        ]);
    }

    public function preview(Request $r, Workspace $workspace, CampaignService $service, LeadFilterService $filters)
    {
        $service->authorize($r->user(), $workspace);
        $r->validate(['filters' => 'required|array']);
        $query = $filters->query($workspace, $filters->validate($workspace, $r->input('filters')));

        return response()->json(['leads' => $query->orderBy('id')->paginate(25, ['id', 'display_name'])]);
    }

    public function store(Request $r, Workspace $workspace, CampaignService $service)
    {
        $c = $service->confirm($workspace, $r->user(), $r->all());

        return redirect()->route('workspaces.campaigns.show', [$workspace, $c]);
    }

    public function show(Request $r, Workspace $workspace, Campaign $campaign, CampaignService $service)
    {
        $service->authorize($r->user(), $workspace);
        abort_unless($campaign->workspace_id === $workspace->id && ! $campaign->archived_at, 404);
        $counts = $campaign->leads()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return Inertia::render('campaigns/show', ['workspace' => $workspace->only('id', 'name', 'timezone'), 'campaign' => $campaign, 'counts' => $counts,
            'leads' => $campaign->leads()->orderBy('id')->paginate(25), 'catalog' => app(LeadFilterService::class)->catalog($workspace), 'flowName' => $workspace->flows()->whereKey($campaign->flow_id)->value('name')]);
    }

    public function control(Request $r, Workspace $workspace, int $campaign, string $action, CampaignService $service)
    {
        abort_unless(in_array($action, ['pause', 'resume', 'cancel', 'delete'], true), 404);
        $service->control($workspace, $r->user(), $campaign, $action);

        return $action === 'delete' ? redirect()->route('workspaces.campaigns.index', $workspace) : back();
    }

    public function authorization(Request $r, Workspace $workspace, Contact $lead, CampaignService $service)
    {
        $service->authorize($r->user(), $workspace);
        abort_unless($lead->workspace_id === $workspace->id, 404);
        $data = $r->validate(['authorized' => 'required|boolean', 'source' => 'required_if:authorized,true|nullable|string|max:255']);
        DB::transaction(function () use ($lead, $data, $r, $workspace) {
            $contact = Contact::whereKey($lead->id)->lockForUpdate()->firstOrFail();
            app(AuditLogService::class)->record($workspace, 'campaign.authorization', $r->user(), $contact, payload: $data);
            $contact->update($data['authorized'] ? ['campaign_authorized_at' => now(), 'campaign_authorization_source' => $data['source'], 'campaign_opted_out_at' => null] : ['campaign_opted_out_at' => now()]);
        });

        return back();
    }
}
