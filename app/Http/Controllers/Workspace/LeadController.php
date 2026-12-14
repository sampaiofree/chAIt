<?php

namespace App\Http\Controllers\Workspace;

use App\Enums\WhatsAppNumberStatus;
use App\Enums\WorkspaceRole;
use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\Thread;
use App\Models\UazapiConnection;
use App\Models\Workspace;
use App\Services\Chat\ChatProjection;
use App\Services\Chat\ChatPublisher;
use App\Services\Contacts\ContactIdentity;
use App\Services\Contacts\ContactPhoneIdentity;
use App\Services\Contacts\ContactReset;
use App\Services\Contacts\LeadDeletion;
use App\Services\Contacts\LeadFilterService;
use App\Services\Uazapi\WhatsAppNumberChecker;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class LeadController extends Controller
{
    private function access(Request $r, Workspace $w, bool $edit = false): void
    {
        abort_unless($r->user()->hasLeadPermission($w, 'can_view_leads') && (! $edit || $r->user()->hasLeadPermission($w, 'can_edit_leads')), 403);
    }

    public function index(Request $r, Workspace $workspace)
    {
        $this->access($r, $workspace);
        $service = app(LeadFilterService::class);
        $data = $service->validate($workspace, $r->all());
        $q = $service->query($workspace, $data)->with(['tags:id,name,color', 'channels']);

        $leads = $q->orderBy('created_at', $data['order'] ?? 'desc')->orderBy('id', $data['order'] ?? 'desc')->paginate(25)->withQueryString()
            ->through(fn (Contact $lead) => array_merge($lead->makeHidden('channels')->toArray(), ['phone' => $lead->displayPhone()]));

        return Inertia::render('leads/index', ['workspace' => $workspace->only('id', 'name'), 'leads' => $leads, 'filters' => $data, 'tags' => $workspace->tags()->orderBy('name')->get(), 'filterCatalog' => $service->catalog($workspace), 'canEdit' => $r->user()->hasLeadPermission($workspace, 'can_edit_leads'), 'canCreateTags' => $r->user()->hasLeadPermission($workspace, 'can_create_tags'), 'canCreateFields' => $r->user()->hasLeadPermission($workspace, 'can_create_contact_fields')]);
    }

    public function show(Request $r, Workspace $workspace, Contact $lead)
    {
        $this->access($r, $workspace);
        abort_unless($lead->workspace_id === $workspace->id, 404);
        $member = $r->user()->membershipFor($workspace);
        $threads = Thread::where('workspace_id', $workspace->id)->where('contact_id', $lead->id)->whereHas('uazapiConnection', fn ($q) => $q->where('workspace_id', $workspace->id));
        $member->scopeVisibleThreads($threads);

        $lead->load(['tags', 'customFieldValues', 'channels']);

        return Inertia::render('leads/show', ['workspace' => $workspace->only('id', 'name'), 'lead' => array_merge($lead->toArray(), ['phone' => $lead->displayPhone()]), 'tags' => $workspace->tags()->orderBy('name')->get(), 'fields' => $workspace->contactCustomFields()->orderBy('name')->get(), 'canStartConversation' => ($member->seesAllThreads() || ($member->can_view_unassigned && $member->canSeeOwnThreads())) && (bool) $lead->whatsAppAddress(), 'threadId' => $threads->latest('id')->value('id'), 'canManageCampaigns' => $r->user()->canAccessWorkspace($workspace, WorkspaceRole::Admin), 'canEdit' => $r->user()->hasLeadPermission($workspace, 'can_edit_leads'), 'canCreateTags' => $r->user()->hasLeadPermission($workspace, 'can_create_tags'), 'canCreateFields' => $r->user()->hasLeadPermission($workspace, 'can_create_contact_fields')]);
    }

    public function openConversation(Request $r, Workspace $workspace, Contact $lead)
    {
        $this->access($r, $workspace);
        abort_unless($lead->workspace_id === $workspace->id, 404);
        $thread = DB::transaction(function () use ($r, $workspace, $lead) {
            $connection = UazapiConnection::where('workspace_id', $workspace->id)->firstOrFail();
            $query = $lead->threads()->where('uazapi_connection_id', $connection->id);
            $external = (clone $query)->latest('id')->value('external_chat_id') ?? $lead->whatsAppAddress();
            abort_unless($external, 422, 'Contato sem WhatsApp válido.');
            app(ContactReset::class)->lock($workspace->id, $external);
            $lead = Contact::whereKey($lead->id)->lockForUpdate()->firstOrFail();
            $member = $r->user()->membershipFor($workspace);
            $visible = clone $query;
            $member->scopeVisibleThreads($visible);
            $thread = $visible->latest('id')->first();
            if ($thread) {
                return $thread;
            }
            abort_unless(($member->seesAllThreads() || ($member->can_view_unassigned && $member->canSeeOwnThreads())) && ! $query->exists(), 403, 'Sem permissão para abrir esta conversa.');
            $thread = app(ChatProjection::class)->sync($connection, ['wa_chatid' => $external], null, true);
            abort_unless($thread && $thread->contact_id === $lead->id, 409);

            return $thread;
        }, 3);

        return response()->json(['data' => ['thread_id' => $thread->id]]);
    }

    public function destroy(Request $r, Workspace $workspace, Contact $lead)
    {
        $this->access($r, $workspace, true);
        abort_unless($lead->workspace_id === $workspace->id, 404);
        app(LeadDeletion::class)->delete($workspace, $lead, $r->user());

        return back()->with('success', 'Lead excluído.');
    }

    private function validated(Request $r, Workspace $w): array
    {
        return $r->validate(['display_name' => 'nullable|string|max:255', 'email' => 'nullable|email|max:255', 'cpf' => 'nullable|string|max:14', 'observations' => 'nullable|string|max:10000', 'tag_ids' => 'sometimes|array', 'tag_ids.*' => ['integer', Rule::exists('tags', 'id')->where('workspace_id', $w->id)], 'values' => 'sometimes|array', 'values.*' => 'nullable|string|max:10000']);
    }

    public function store(Request $r, Workspace $workspace)
    {
        $this->access($r, $workspace, true);
        $data = $this->validated($r, $workspace);
        $r->validate(['phone' => 'required|string|max:40']);
        $phone = app(ContactPhoneIdentity::class)->normalize($r->input('phone'));
        if (! $phone) {
            throw ValidationException::withMessages(['phone' => 'Informe um WhatsApp válido com código do país.']);
        }
        if (Contact::where('workspace_id', $workspace->id)->whereIn('phone', app(ContactPhoneIdentity::class)->variants($phone))->exists()) {
            throw ValidationException::withMessages(['phone' => 'Este WhatsApp já está cadastrado. Busque o número na lista de Leads.']);
        }
        $connection = UazapiConnection::where('workspace_id', $workspace->id)->first();
        if (! $connection) {
            throw ValidationException::withMessages(['phone' => 'Não foi possível verificar este número. Conecte o WhatsApp deste workspace e tente novamente.']);
        }
        $verification = app(WhatsAppNumberChecker::class)->check($connection, $phone);
        if ($verification->status === WhatsAppNumberStatus::NotRegistered) {
            throw ValidationException::withMessages(['phone' => 'Este número não está cadastrado no WhatsApp.']);
        }
        if ($verification->status === WhatsAppNumberStatus::Unavailable) {
            $wait = $verification->retryAfter ? " Aguarde {$verification->retryAfter} segundos antes de tentar novamente." : '';
            throw ValidationException::withMessages(['phone' => 'Não foi possível verificar este número. Confira a conexão do WhatsApp e tente novamente.'.$wait]);
        }
        $contact = DB::transaction(function () use ($workspace, $phone, $data) {
            $identity = app(ContactIdentity::class);
            if ($identity->findLocked($workspace->id, $phone)) {
                throw ValidationException::withMessages(['phone' => 'Este WhatsApp já está cadastrado. Busque o número na lista de Leads.']);
            }
            $c = $identity->locked($workspace->id, $phone);
            $c->update(collect($data)->except(['tag_ids', 'values'])->all());
            $c->tags()->sync(collect($data['tag_ids'] ?? [])->mapWithKeys(fn ($id) => [$id => ['workspace_id' => $workspace->id]])->all());

            return $c;
        });

        return redirect()->route('workspaces.leads.show', [$workspace, $contact]);
    }

    public function update(Request $r, Workspace $workspace, Contact $lead)
    {
        $this->access($r, $workspace, true);
        abort_unless($lead->workspace_id === $workspace->id, 404);
        $data = $this->validated($r, $workspace);
        DB::transaction(function () use ($workspace, $lead, $data) {
            $lead = Contact::whereKey($lead->id)->lockForUpdate()->firstOrFail();
            $lead->update(collect($data)->except(['tag_ids', 'values'])->all());
            if (array_key_exists('tag_ids', $data)) {
                $lead->tags()->sync(collect($data['tag_ids'])->mapWithKeys(fn ($id) => [$id => ['workspace_id' => $workspace->id]])->all());
            }foreach ($data['values'] ?? [] as $id => $value) {
                abort_unless($workspace->contactCustomFields()->whereKey($id)->exists(), 422);
                $lead->customFieldValues()->updateOrCreate(['field_id' => $id], ['workspace_id' => $workspace->id, 'value' => $value]);
            }
        });
        foreach ($lead->threads as $thread) {
            app(ChatPublisher::class)->thread($thread->id);
        }

        return back()->with('success', 'Lead salvo.');
    }
}
