<?php

use App\Http\Controllers\Admin\AgencyController;
use App\Http\Controllers\Admin\UserController as AdminUserController;
use App\Http\Controllers\Agency\ClientController;
use App\Http\Controllers\Agency\RegistrationWebhookController;
use App\Http\Controllers\Agency\SettingsController;
use App\Http\Controllers\Auth\AccountDeletionController;
use App\Http\Controllers\Auth\PublicRegistrationController;
use App\Http\Controllers\Auth\TemporaryPasswordController;
use App\Http\Controllers\Chat\ChatController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\Workspace\CampaignController;
use App\Http\Controllers\Workspace\CurrentWorkspaceController;
use App\Http\Controllers\Workspace\ExternalWebhookController;
use App\Http\Controllers\Workspace\FlowAssistantController;
use App\Http\Controllers\Workspace\FlowController;
use App\Http\Controllers\Workspace\FlowTransportController;
use App\Http\Controllers\Workspace\LeadController;
use App\Http\Controllers\Workspace\LeadConversationExportController;
use App\Http\Controllers\Workspace\SequenceController;
use App\Http\Controllers\Workspace\UazapiChatController;
use App\Http\Middleware\EnsureAgencyAdmin;
use App\Http\Middleware\EnsureSystemAdmin;
use App\Http\Middleware\RequireConnectedChat;
use App\Models\Thread;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Chat\ChatConnectionAccess;
use App\Services\Tenancy\TenantContext;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Laravel\Fortify\Features;
use Laravel\Fortify\Http\Controllers\AuthenticatedSessionController;

Route::get('/register', function () {
    abort_unless(Features::enabled(Features::registration()), 404);

    return Inertia::render('auth/register');
})->name('register');
Route::post('/register', [PublicRegistrationController::class, 'start'])->middleware('throttle:5,60')->name('register.store');
Route::get('/register/confirm', [PublicRegistrationController::class, 'show']);
Route::post('/register/confirm', [PublicRegistrationController::class, 'confirm'])->middleware('throttle:10,1');
Route::post('/register/resend', [PublicRegistrationController::class, 'resend'])->middleware('throttle:5,60');
Route::get('/exclusao-de-conta', [AccountDeletionController::class, 'show']);
Route::post('/exclusao-de-conta', [AccountDeletionController::class, 'start'])->middleware('throttle:5,60');
Route::post('/exclusao-de-conta/confirmar', [AccountDeletionController::class, 'confirm'])->middleware('throttle:10,1');
Route::inertia('/suporte', 'support')->name('support');
foreach (['privacidade', 'termos'] as $page) {
    Route::get('/'.$page, function () use ($page) {
        $tenant = app(TenantContext::class)->current();
        if ($tenant->isAgency()) {
            $url = $page === 'termos' ? $tenant->terms_url : $tenant->privacy_url;
            abort_unless($url, 404);

            return redirect()->away($url);
        }

        return Inertia::render('legal', ['section' => $page, 'legal' => config('legal')]);
    });
}

Route::middleware(['auth', EnsureSystemAdmin::class])->prefix('admin/agencias')->group(function () {
    Route::get('/', [AgencyController::class, 'index']);
    Route::post('/', [AgencyController::class, 'store']);
    Route::get('/{agency}/editar', [AgencyController::class, 'index']);
    Route::patch('/{agency}', [AgencyController::class, 'update']);
});

Route::middleware(['auth', 'verified', EnsureAgencyAdmin::class])->prefix('agencia')->group(function () {
    Route::prefix('cadastros-automaticos')->group(function () {
        Route::get('/', [RegistrationWebhookController::class, 'index']);
        Route::post('/', [RegistrationWebhookController::class, 'store']);
        Route::get('/{registration}', [RegistrationWebhookController::class, 'edit']);
        Route::put('/{registration}', [RegistrationWebhookController::class, 'update']);
        Route::get('/{registration}/snapshot', [RegistrationWebhookController::class, 'poll']);
        Route::post('/{registration}/sample', [RegistrationWebhookController::class, 'sample']);
        Route::delete('/{registration}/sample', [RegistrationWebhookController::class, 'clearSample']);
        Route::post('/{registration}/capture', [RegistrationWebhookController::class, 'capture']);
        Route::post('/{registration}/simulate', [RegistrationWebhookController::class, 'simulate']);
        Route::post('/{registration}/rotate', [RegistrationWebhookController::class, 'rotate']);
        Route::post('/{registration}/deliveries/{delivery}/retry', [RegistrationWebhookController::class, 'retry'])->middleware('throttle:5,1');
    });
    Route::get('/clientes', [ClientController::class, 'index']);
    Route::post('/clientes', [ClientController::class, 'store']);
    Route::get('/configuracoes', [SettingsController::class, 'edit']);
    Route::post('/configuracoes', [SettingsController::class, 'update']);
    Route::put('/configuracoes/smtp', [SettingsController::class, 'smtp']);
    Route::post('/configuracoes/smtp/testar', [SettingsController::class, 'test'])->middleware('throttle:3,1');
});
Route::middleware('auth')->group(function () {
    Route::get('/primeiro-acesso/senha', [TemporaryPasswordController::class, 'edit']);
    Route::post('/primeiro-acesso/senha', [TemporaryPasswordController::class, 'update']);
});
Route::post('/webhooks/agencia-cadastros/{registrationKey}', [RegistrationWebhookController::class, 'receive'])
    ->withoutMiddleware(PreventRequestForgery::class);
Route::middleware(['auth', EnsureSystemAdmin::class])->get('/admin/exclusoes', function () {
    return Inertia::render('admin/deletion-requests', ['requests' => DB::table('account_deletion_requests')->join('users', 'users.id', '=', 'account_deletion_requests.user_id')->select('users.id', 'users.name', 'users.email', 'account_deletion_requests.created_at', 'account_deletion_requests.origin')->latest('account_deletion_requests.created_at')->get()->map(function ($item) {
        $item->workspaces = User::find($item->id)->workspaces()->pluck('name');

        return $item;
    })]);
});

Route::get('/', [AuthenticatedSessionController::class, 'create'])
    ->middleware('guest')
    ->name('home');

Route::middleware(['auth', 'verified', RequireConnectedChat::class])->group(function () {
    Route::middleware(EnsureSystemAdmin::class)->prefix('admin/usuarios')->name('admin.users.')->group(function () {
        Route::get('/', [AdminUserController::class, 'index'])->name('index');
        Route::post('/', [AdminUserController::class, 'store'])->name('store');
        Route::post('{user}/workspaces', [AdminUserController::class, 'storeWorkspace'])->name('workspaces.store');
        Route::get('{user}/editar', [AdminUserController::class, 'edit'])->name('edit');
        Route::patch('{user}', [AdminUserController::class, 'update'])->name('update');
    });
    Route::post('workspaces/{workspace}/activity', function (Request $request, Workspace $workspace) {
        abort_unless($request->user()->canAccessWorkspace($workspace), 403);

        return response()->noContent();
    });
    Route::get('workspaces/{workspace}/chat-access', function (Request $request, Workspace $workspace) {
        $request->user()->unsetRelation('memberships');
        abort_unless($request->user()->canAccessWorkspace($workspace), 403);

        $ids = $request->validate(['draft_ids' => ['sometimes', 'array', 'max:200'], 'draft_ids.*' => ['integer', 'min:1']])['draft_ids'] ?? [];
        $ids = array_map('intval', $ids);
        $member = $request->user()->membershipFor($workspace);
        $visible = $member->scopeVisibleThreads(Thread::whereIn('id', $ids))->pluck('id')->all();
        $state = $member->canAccessChat()
            ? app(ChatConnectionAccess::class)->state($workspace)
            : ['allowed' => false, 'status' => 'forbidden'];

        return response()->json([...$state, 'permissions_signature' => $member->chatPermissionsSignature(), 'revoked_draft_ids' => array_values(array_diff($ids, $visible))]);
    });
    Route::prefix('workspaces/{workspace}/campaigns')->name('workspaces.campaigns.')->group(function () {
        Route::get('/', [CampaignController::class, 'index'])->name('index');
        Route::post('/preview', [CampaignController::class, 'preview'])->name('preview');
        Route::post('/', [CampaignController::class, 'store'])->name('store');
        Route::get('/{campaign}', [CampaignController::class, 'show'])->name('show');
        Route::post('/{campaign}/{action}', [CampaignController::class, 'control'])->name('control');
    });
    Route::get('workspaces/{workspace}/leads', [LeadController::class, 'index'])->name('workspaces.leads.index');
    Route::post('workspaces/{workspace}/leads', [LeadController::class, 'store'])->name('workspaces.leads.store');
    Route::post('workspaces/{workspace}/leads/exports', [LeadConversationExportController::class, 'store'])->middleware('throttle:3,1')->name('workspaces.leads.exports.store');
    Route::get('workspaces/{workspace}/leads/exports', [LeadConversationExportController::class, 'show'])->name('workspaces.leads.exports.show');
    Route::get('workspaces/{workspace}/leads/exports/{export}/download', [LeadConversationExportController::class, 'download'])->whereUuid('export')->name('workspaces.leads.exports.download');
    Route::get('workspaces/{workspace}/leads/{lead}', [LeadController::class, 'show'])->name('workspaces.leads.show');
    Route::delete('workspaces/{workspace}/leads/{lead}', [LeadController::class, 'destroy'])->name('workspaces.leads.destroy');
    Route::post('workspaces/{workspace}/conversations/leads/{lead}/open', [LeadController::class, 'openConversation'])->name('workspaces.leads.conversation');
    Route::patch('workspaces/{workspace}/leads/{lead}', [LeadController::class, 'update'])->name('workspaces.leads.update');
    Route::post('workspaces/{workspace}/uazapi/import', [ChatController::class, 'import'])->name('workspaces.uazapi.import');
    Route::post('workspaces/{workspace}/uazapi/diagnose', [UazapiChatController::class, 'diagnose'])->name('workspaces.uazapi.diagnose');
    Route::get('workspaces/{workspace}/webhooks', [ExternalWebhookController::class, 'index'])->name('workspaces.webhooks.index');
    Route::post('workspaces/{workspace}/webhooks', [ExternalWebhookController::class, 'store'])->name('workspaces.webhooks.store');
    Route::get('workspaces/{workspace}/webhooks/{webhook}', [ExternalWebhookController::class, 'edit'])->name('workspaces.webhooks.edit');
    Route::put('workspaces/{workspace}/webhooks/{webhook}', [ExternalWebhookController::class, 'update'])->name('workspaces.webhooks.update');
    Route::get('workspaces/{workspace}/webhooks/{webhook}/snapshot', [ExternalWebhookController::class, 'poll'])->name('workspaces.webhooks.snapshot');
    Route::post('workspaces/{workspace}/webhooks/{webhook}/sample', [ExternalWebhookController::class, 'sample'])->name('workspaces.webhooks.sample');
    Route::delete('workspaces/{workspace}/webhooks/{webhook}/sample', [ExternalWebhookController::class, 'clearSample'])->name('workspaces.webhooks.sample.clear');
    Route::post('workspaces/{workspace}/webhooks/{webhook}/capture', [ExternalWebhookController::class, 'capture'])->name('workspaces.webhooks.capture');
    Route::post('workspaces/{workspace}/webhooks/{webhook}/simulate', [ExternalWebhookController::class, 'simulate'])->name('workspaces.webhooks.simulate');
    Route::post('workspaces/{workspace}/current', CurrentWorkspaceController::class)->name('workspaces.current');
    Route::get('dashboard', DashboardController::class)->name('dashboard');
    Route::get('workspaces/{workspace}/uazapi/connection', [UazapiChatController::class, 'connection'])->name('workspaces.uazapi.connection');
    Route::get('workspaces/{workspace}/sequences', [SequenceController::class, 'index'])->name('workspaces.sequences.index');
    Route::post('workspaces/{workspace}/sequences', [SequenceController::class, 'store'])->name('workspaces.sequences.store');
    Route::get('workspaces/{workspace}/sequences/{sequence}', [SequenceController::class, 'edit'])->name('workspaces.sequences.edit');
    Route::put('workspaces/{workspace}/sequences/{sequence}', [SequenceController::class, 'update'])->name('workspaces.sequences.update');
    Route::post('workspaces/{workspace}/sequences/{sequence}/publish', [SequenceController::class, 'publish'])->name('workspaces.sequences.publish');
    Route::post('workspaces/{workspace}/sequences/{sequence}/deactivate', [SequenceController::class, 'deactivate'])->name('workspaces.sequences.deactivate');
    Route::post('workspaces/{workspace}/sequences/{sequence}/activate', [SequenceController::class, 'activate'])->name('workspaces.sequences.activate');
    Route::get('workspaces/{workspace}/contacts/{contact}/sequence-enrollment', [SequenceController::class, 'enrollment'])->name('workspaces.contacts.sequence-enrollment');
    Route::post('workspaces/{workspace}/contacts/{contact}/sequence-enrollment', [SequenceController::class, 'enroll'])->name('workspaces.contacts.sequence-enroll');
    Route::prefix('workspaces/{workspace}/flows/{flow}')->name('workspaces.flows.')->group(function () {
        Route::post('import/validate', [FlowTransportController::class, 'validateImport'])->name('import.validate');
        Route::post('import', [FlowTransportController::class, 'import'])->name('import');
        Route::get('export', [FlowTransportController::class, 'export'])->name('export');
        Route::get('ai-guide', [FlowTransportController::class, 'guide'])->name('ai-guide');
        Route::get('assistant', [FlowAssistantController::class, 'state'])->name('assistant.state');
        Route::get('assistant/models', [FlowAssistantController::class, 'models'])->name('assistant.models');
        Route::post('assistant/messages', [FlowAssistantController::class, 'message'])->name('assistant.message');
        Route::post('assistant/plans/{plan}/approve', [FlowAssistantController::class, 'approve'])->name('assistant.approve');
        Route::post('assistant/runs/{run}/stop', [FlowAssistantController::class, 'stop'])->name('assistant.stop');
        Route::post('assistant/runs/{run}/resume', [FlowAssistantController::class, 'resume'])->name('assistant.resume');
        Route::delete('editor-state', [FlowAssistantController::class, 'discardSession'])->name('editor-state.discard');
        Route::put('editor-state', [FlowAssistantController::class, 'updateSession'])->name('editor-state.update');
    });
    Route::get('workspaces/{workspace}/flows', [FlowController::class, 'index'])->name('workspaces.flows.index');
    Route::post('workspaces/{workspace}/flows', [FlowController::class, 'store'])->name('workspaces.flows.store');
    Route::post('workspaces/{workspace}/flow-folders', [FlowController::class, 'storeFolder'])->name('workspaces.flow-folders.store');
    Route::patch('workspaces/{workspace}/flow-folders/{folder}', [FlowController::class, 'updateFolder'])->name('workspaces.flow-folders.update');
    Route::delete('workspaces/{workspace}/flow-folders/{folder}', [FlowController::class, 'deleteFolder'])->name('workspaces.flow-folders.delete');
    Route::patch('workspaces/{workspace}/flows/{flow}/folder', [FlowController::class, 'moveToFolder'])->name('workspaces.flows.folder');
    Route::get('workspaces/{workspace}/flows/{flow}/events', [FlowController::class, 'events'])->name('workspaces.flows.events');
    Route::get('workspaces/{workspace}/flows/{flow}', [FlowController::class, 'edit'])->name('workspaces.flows.edit');
    Route::patch('workspaces/{workspace}/flows/{flow}', [FlowController::class, 'rename'])->name('workspaces.flows.rename');
    Route::put('workspaces/{workspace}/flows/{flow}', [FlowController::class, 'update'])->name('workspaces.flows.update');
    Route::delete('workspaces/{workspace}/flows/{flow}', [FlowController::class, 'destroy'])->name('workspaces.flows.destroy');
    Route::post('workspaces/{workspace}/flows/{flow}/activate', [FlowController::class, 'activate'])->name('workspaces.flows.activate');
    Route::post('workspaces/{workspace}/flows/{flow}/edit-lock', [FlowController::class, 'acquireEditLock'])->name('workspaces.flows.edit-lock.acquire');
    Route::delete('workspaces/{workspace}/flows/{flow}/edit-lock', [FlowController::class, 'releaseEditLock'])->name('workspaces.flows.edit-lock.release');
    Route::post('workspaces/{workspace}/flows/{flow}/deactivate', [FlowController::class, 'deactivate'])->name('workspaces.flows.deactivate');
    Route::post('workspaces/{workspace}/flows/{flow}/assets', [FlowController::class, 'upload'])->name('workspaces.flows.assets');
    Route::get('workspaces/{workspace}/flows/{flow}/assets/{asset}/preview', [FlowController::class, 'previewAsset'])->name('workspaces.flows.assets.preview');
    Route::post('workspaces/{workspace}/flow-fields', [FlowController::class, 'storeField'])->name('workspaces.flow-fields.store');
    Route::post('workspaces/{workspace}/flow-tags', [FlowController::class, 'storeTag'])->name('workspaces.flow-tags.store');
    Route::get('workspaces/{workspace}/flow-triggers', [FlowController::class, 'triggers'])->name('workspaces.flow-triggers.index');
    Route::put('workspaces/{workspace}/flow-triggers', [FlowController::class, 'saveTriggers'])->name('workspaces.flow-triggers.update');
    Route::post('workspaces/{workspace}/uazapi/connect', [UazapiChatController::class, 'start'])->name('workspaces.uazapi.connect');
    Route::get('workspaces/{workspace}/uazapi/status', [UazapiChatController::class, 'status'])->name('workspaces.uazapi.status');
    Route::get('workspaces/{workspace}/conversations', [UazapiChatController::class, 'index'])->name('workspaces.conversations.index');
    Route::get('workspaces/{workspace}/conversations/{thread}/messages', [UazapiChatController::class, 'history'])->name('workspaces.conversations.messages');
    Route::post('workspaces/{workspace}/conversations/{thread}/read', [UazapiChatController::class, 'markRead'])->name('workspaces.conversations.read');
    Route::get('workspaces/{workspace}/conversations/{thread}/avatar', [UazapiChatController::class, 'avatar'])->name('workspaces.conversations.avatar');
    Route::get('workspaces/{workspace}/conversations/{thread}/media/{messageId}', [UazapiChatController::class, 'media'])->name('workspaces.conversations.media');
    Route::post('workspaces/{workspace}/conversations/{thread}/open', [UazapiChatController::class, 'open'])->name('workspaces.conversations.open');
    Route::post('workspaces/{workspace}/conversations/{thread}/claim', [UazapiChatController::class, 'claim'])->name('workspaces.conversations.claim');
    Route::post('workspaces/{workspace}/conversations/{thread}/assign', [UazapiChatController::class, 'assignTo'])->name('workspaces.conversations.assign');
    Route::post('workspaces/{workspace}/conversations/{thread}/finish', [UazapiChatController::class, 'finish'])->name('workspaces.conversations.finish');
    Route::post('workspaces/{workspace}/conversations/{thread}/automations/pause', [UazapiChatController::class, 'pauseAutomations'])->name('workspaces.conversations.automations.pause');
    Route::post('workspaces/{workspace}/conversations/{thread}/automations/resume', [UazapiChatController::class, 'resumeAutomations'])->name('workspaces.conversations.automations.resume');
    Route::get('workspaces/{workspace}/conversations/{thread}/flows', [UazapiChatController::class, 'availableFlows'])->name('workspaces.conversations.flows.index');
    Route::post('workspaces/{workspace}/conversations/{thread}/flows', [UazapiChatController::class, 'startFlow'])->name('workspaces.conversations.flows.store');
    Route::post('workspaces/{workspace}/conversations/{thread}/send', [UazapiChatController::class, 'send'])->name('workspaces.conversations.send');
    Route::put('workspaces/{workspace}/conversations/{thread}/contact', [UazapiChatController::class, 'updateContact'])->name('workspaces.conversations.contact');
    Route::post('workspaces/{workspace}/conversations/{thread}/notes', [UazapiChatController::class, 'addNote'])->name('workspaces.conversations.notes');
});

Route::post('webhooks/uazapi/{connection}/{secret}', [UazapiChatController::class, 'webhook'])
    ->name('webhooks.uazapi');

Route::post('webhooks/{endpointKey}', [ExternalWebhookController::class, 'receive'])
    ->where('endpointKey', '[a-f0-9]{64}')
    ->withoutMiddleware(PreventRequestForgery::class)
    ->name('webhooks.external.receive');

require __DIR__.'/settings.php';
