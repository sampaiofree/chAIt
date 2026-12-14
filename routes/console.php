<?php

use App\Jobs\ProcessFlowExecution;
use App\Jobs\ReconcileAiSend;
use App\Models\AgencyRegistrationReceipt;
use App\Models\ExternalWebhookEvent;
use App\Models\ExternalWebhookReceipt;
use App\Models\FlowExecution;
use App\Models\UazapiConnection;
use App\Services\AgencyRegistrations\AccessEmailDelivery;
use App\Services\Campaigns\CampaignScheduler;
use App\Services\Chat\ChatConnectionAccess;
use App\Services\Chat\ChatMaintenance;
use App\Services\Contacts\LeadConversationExport;
use App\Services\Flows\FlowAssetCleanup;
use App\Services\Flows\FlowMenuRuntime;
use App\Services\Flows\FlowMessageGrouping;
use App\Services\Sequences\SequenceScheduler;
use App\Services\Uazapi\UazapiClient;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('sequences:tick', function () {
    $count = app(SequenceScheduler::class)->tick();
    $this->info("Etapas elegíveis encaminhadas: {$count}");
})->purpose('Reconcilia participações e encaminha a próxima etapa elegível');

Schedule::command('sequences:tick')->everyMinute()->withoutOverlapping();

Artisan::command('webhooks:prune-receipts', function () {
    $count = ExternalWebhookReceipt::where('created_at', '<', now()->subDays(config('external-webhooks.receipt_retention_days')))->delete();
    $this->info("Recebimentos removidos: {$count}");
})->purpose('Remove metadados de Webhooks externos com mais de 30 dias');

Schedule::command('webhooks:prune-receipts')->daily()->withoutOverlapping();

Artisan::command('webhooks:prune-events', function () {
    $count = ExternalWebhookEvent::where('completed_at', '<', now()->subDays(config('external-webhooks.event_retention_days')))->delete();
    $this->info("Chaves de eventos removidas: {$count}");
})->purpose('Remove chaves de idempotência após a janela configurada');
Schedule::command('webhooks:prune-events')->daily()->withoutOverlapping();

Artisan::command('webhooks:recover-flows', function () {
    // A queue outage after commit must not require replaying CRM effects or creating a new execution.
    FlowExecution::where('trigger_source', 'webhook')->where('status', 'running')
        ->where('updated_at', '<', now()->subMinute())
        ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('flow_events')
            ->whereColumn('flow_events.flow_execution_id', 'flow_executions.id')->where('event_type', '!=', 'started'))
        ->eachById(fn ($execution) => ProcessFlowExecution::dispatch($execution->id));
})->purpose('Reencaminha execuções de webhook que ainda não avançaram do início');
Schedule::command('webhooks:recover-flows')->everyMinute()->withoutOverlapping();

Artisan::command('agency-registrations:recover-emails', function () {
    $count = app(AccessEmailDelivery::class)->recover();
    $this->info("Envios de acesso encaminhados: {$count}");
});
Schedule::command('agency-registrations:recover-emails')->everyMinute()->withoutOverlapping();

Artisan::command('agency-registrations:prune-receipts', function () {
    $count = AgencyRegistrationReceipt::where('created_at', '<', now()->subDays(30))->delete();
    $this->info("Recebimentos removidos: {$count}. Operações e proteção contra duplicação preservadas.");
});
Schedule::command('agency-registrations:prune-receipts')->daily()->withoutOverlapping();

Artisan::command('menus:tick', function () {
    $count = app(FlowMenuRuntime::class)->tick();
    $this->info("Esperas de Menu verificadas: {$count}");
})->purpose('Recupera envios pendentes e expira Menus de todos os fluxos');

Schedule::command('menus:tick')->everyMinute()->withoutOverlapping();

Artisan::command('flows:reconcile-sends', function () {
    FlowExecution::whereIn('status', ['running', 'waiting_ai'])->where(function ($q) {
        $q->whereNotNull('context->pending_track_id')->orWhereNotNull('context->ai_pending_send');
    })->eachById(function ($execution) {
        if (isset($execution->context['ai_pending_send'])) {
            ReconcileAiSend::dispatch($execution->context['ai_pending_send']['session_id']);
        } else {
            ProcessFlowExecution::dispatch($execution->id);
        }
    });
})->purpose('Recupera intenções de transporte sem reconstruir mensagens');
Schedule::command('flows:reconcile-sends')->everyMinute()->withoutOverlapping();

Artisan::command('chat:recover', function () {
    app(ChatMaintenance::class)->recover();
    app(FlowMessageGrouping::class)->recover();
})->purpose('Reencaminha somente eventos e operações já aceitos pelo CHAIT');
Artisan::command('chat:prune', function () {
    app(ChatMaintenance::class)->prune();
})->purpose('Descarta conteúdo temporário do chat após 24 horas');
Artisan::command('chat:metrics', function () {
    $this->line(json_encode(app(ChatMaintenance::class)->metrics(), JSON_THROW_ON_ERROR));
})->purpose('Expõe diagnóstico técnico do chat, sem conteúdo');
Artisan::command('chat:inspect-webhook {connectionId}', function (UazapiClient $uazapi) {
    $connection = UazapiConnection::findOrFail((int) $this->argument('connectionId'));
    try {
        $webhooks = $uazapi->webhookConfiguration($connection);
    } catch (Throwable) {
        $this->error('Não foi possível consultar a configuração do webhook da instância.');

        return 1;
    }
    $secret = hash_hmac('sha256', 'uazapi-webhook:'.$connection->id, (string) config('app.key'));
    $expected = route('webhooks.uazapi', ['connection' => $connection->id, 'secret' => $secret]);
    $summary = collect($webhooks)->filter(fn ($webhook) => is_array($webhook))->map(fn (array $webhook) => [
        'enabled' => $webhook['enabled'] ?? null,
        'url_matches_expected' => hash_equals($expected, (string) ($webhook['url'] ?? '')),
        'events' => $webhook['events'] ?? [],
        'excludeMessages' => $webhook['excludeMessages'] ?? [],
        'addUrlEvents' => $webhook['addUrlEvents'] ?? null,
        'addUrlTypesMessages' => $webhook['addUrlTypesMessages'] ?? null,
    ])->values()->all();
    $this->line(json_encode(['connection_id' => $connection->id, 'webhooks' => $summary], JSON_THROW_ON_ERROR));
})->purpose('Confere a configuração UAZAPI sem imprimir URL, token ou conteúdo');
Artisan::command('chat:register-local-webhook {origin}', function (UazapiClient $uazapi) {
    if (! app()->environment('local')) {
        $this->error('Este comando é exclusivo do ambiente local.');

        return 1;
    }

    $origin = rtrim((string) $this->argument('origin'), '/');
    if (! preg_match('~^https://[a-z0-9-]+\.trycloudflare\.com$~i', $origin)) {
        $this->error('Informe a origem HTTPS do Quick Tunnel de webhook.');

        return 1;
    }

    $count = 0;
    foreach (UazapiConnection::where('status', 'connected')->cursor() as $connection) {
        $secret = hash_hmac('sha256', 'uazapi-webhook:'.$connection->id, (string) config('app.key'));
        $path = route('webhooks.uazapi', ['connection' => $connection->id, 'secret' => $secret], false);
        try {
            $uazapi->configureWebhook($connection, $origin.$path);
            $count++;
        } catch (Throwable) {
            $this->error("Falha ao registrar o webhook da conexão {$connection->id}.");

            return 1;
        }
    }

    $this->info("Webhooks registrados: {$count}. Guarde o túnel ativo durante o teste.");

    return 0;
})->purpose('Registra o Quick Tunnel local na UAZAPI sem exibir os segredos');
Schedule::command('chat:recover')->everyMinute()->withoutOverlapping();
Schedule::command('chat:prune')->everyMinute()->withoutOverlapping();
Schedule::command('horizon:snapshot')->everyFiveMinutes()->withoutOverlapping();

Schedule::call(fn () => DB::table('pending_registrations')->where('created_at', '<', now()->subDay())->delete())->daily()->name('prune-pending-registrations');

Artisan::command('flows:cleanup-assets', function () {
    app(FlowAssetCleanup::class)->run();
    $this->info('Pendências restantes: '.DB::table('flow_asset_deletions')->count());
});
Schedule::command('flows:cleanup-assets')->everyMinute()->withoutOverlapping();

Schedule::call(fn () => app(ChatConnectionAccess::class)->schedule())->everyMinute()->name('chat-active-connections')->withoutOverlapping();

Artisan::command('campaigns:tick', function () {
    $count = app(CampaignScheduler::class)->tick();
    $this->info("Workspaces encaminhados: {$count}");
})->purpose('Processa campanhas elegíveis e recupera notificações de início');
Schedule::command('campaigns:tick')->everySecond()->withoutOverlapping();

Schedule::call(fn () => DB::table('ai_session_actions')->whereNotNull('http_output')->where('http_output_expires_at', '<=', now())->update(['http_output' => null, 'http_output_expires_at' => null]))->everyMinute()->name('prune-ai-http-results')->withoutOverlapping();

Schedule::call(fn () => LeadConversationExport::prune())->hourly()->name('lead-conversation-exports-prune')->withoutOverlapping();
