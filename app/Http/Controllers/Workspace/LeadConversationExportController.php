<?php

namespace App\Http\Controllers\Workspace;

use App\Enums\WorkspaceRole;
use App\Http\Controllers\Controller;
use App\Jobs\ExportLeadConversations;
use App\Models\Workspace;
use App\Services\AuditLogService;
use App\Services\Contacts\LeadConversationExport;
use App\Services\Contacts\LeadFilterService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

class LeadConversationExportController extends Controller
{
    private function authorizeExport(Request $request, Workspace $workspace): void
    {
        abort_unless($request->user()->canAccessWorkspace($workspace, WorkspaceRole::Admin), 403);
    }

    public function store(Request $request, Workspace $workspace, LeadFilterService $filters)
    {
        $this->authorizeExport($request, $workspace);
        $data = $filters->validate($workspace, $request->all());
        $period = $request->validate([
            'message_from' => ['nullable', 'required_with:message_to', 'date_format:Y-m-d'],
            'message_to' => ['nullable', 'required_with:message_from', 'date_format:Y-m-d', 'after_or_equal:message_from'],
        ]);
        $period = array_filter($period, fn ($value) => $value !== null);
        $userId = $request->user()->id;
        $key = LeadConversationExport::key($workspace->id, $userId);
        $lock = Cache::lock($key.':request', 15);
        abort_unless($lock->get(), 409, 'Já existe uma solicitação em andamento.');
        try {
            $current = LeadConversationExport::state($workspace->id, $userId);
            abort_if(in_array($current['status'], ['queued', 'processing'], true), 409, 'Já existe uma exportação em andamento.');
            $id = (string) Str::uuid();
            $state = ['id' => $id, 'status' => 'queued', 'requested_at' => now()->timestamp, 'period' => $period];
            Cache::put($key, $state, now()->addDay());
            try {
                app(AuditLogService::class)->record($workspace, 'lead_conversations.export_requested', $request->user(), payload: ['export_id' => $id]);
                ExportLeadConversations::dispatch($workspace->id, $userId, $id, $data, $period);
            } catch (Throwable $error) {
                Cache::put($key, [...$state, 'status' => 'failed'], now()->addDay());
                report($error);
                abort(503, 'Não foi possível iniciar a exportação.');
            }

            return response()->json($state, 202)->header('Cache-Control', 'no-store');
        } finally {
            $lock->release();
        }
    }

    public function show(Request $request, Workspace $workspace)
    {
        $this->authorizeExport($request, $workspace);

        return response()->json(LeadConversationExport::state($workspace->id, $request->user()->id))->header('Cache-Control', 'no-store');
    }

    public function download(Request $request, Workspace $workspace, string $export)
    {
        $this->authorizeExport($request, $workspace);
        $state = LeadConversationExport::state($workspace->id, $request->user()->id);
        abort_unless($state['status'] === 'ready' && ($state['id'] ?? null) === $export, 404);
        app(AuditLogService::class)->record($workspace, 'lead_conversations.export_downloaded', $request->user(), payload: ['export_id' => $export]);

        return response()->download(LeadConversationExport::path($export), 'conversas-leads-'.$workspace->id.'.json', [
            'Content-Type' => 'application/json',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
