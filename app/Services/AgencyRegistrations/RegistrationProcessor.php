<?php

namespace App\Services\AgencyRegistrations;

use App\Models\AgencyAccessDelivery;
use App\Models\AgencyRegistrationOperation;
use App\Models\AgencyRegistrationWebhook;
use App\Models\User;
use App\Services\CreateUserWorkspace;
use App\Services\ExternalWebhooks\WebhookFailure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

class RegistrationProcessor
{
    public function __construct(private RegistrationDefinition $definition, private CreateUserWorkspace $creator) {}

    public function process(AgencyRegistrationWebhook $webhook, stdClass $payload): array
    {
        $result = DB::transaction(function () use ($webhook, $payload): array {
            $current = AgencyRegistrationWebhook::whereKey($webhook->id)->lockForUpdate()->firstOrFail();
            if ($current->status !== 'active') {
                return ['status' => 'ignored', 'reason' => 'inactive'];
            }
            if (! $this->definition->matches($current, $payload)) {
                return ['status' => 'ignored', 'reason' => 'condition'];
            }
            $data = $this->definition->resolve($current, $payload);
            $existing = AgencyRegistrationOperation::where('webhook_id', $current->id)->where('external_id', $data['external_id'])->first();
            if ($existing) {
                if ($existing->email !== $data['email']) {
                    throw new WebhookFailure('operation_conflict', 'Este ID já foi concluído para outro e-mail.', 409);
                }

                return $this->result($existing, 'duplicate');
            }
            $password = Str::password(20);
            $user = User::where('tenant_id', $current->tenant_id)->whereRaw('LOWER(email) = ?', [$data['email']])->first();
            if (! $user) {
                $user = User::unguarded(fn () => User::firstOrCreate([
                    'tenant_id' => $current->tenant_id, 'email' => $data['email'],
                ], ['name' => $data['name'], 'phone' => $data['phone'], 'password' => $password, 'must_change_password' => true]));
            }
            $created = $user->wasRecentlyCreated;
            $user = User::where('tenant_id', $current->tenant_id)->whereKey($user->id)->lockForUpdate()->firstOrFail();
            if ($user->access_blocked_at) {
                throw new WebhookFailure('account_unavailable', 'Esta conta está indisponível. Contate o administrador.', 409);
            }
            $base = Str::limit('Workspace de '.$user->name, 240, '');
            $names = $user->workspaces()->where('workspaces.tenant_id', $current->tenant_id)->pluck('workspaces.name')->flip();
            $name = $base;
            for ($i = 2; isset($names[$name]); $i++) {
                $name = $base.' ('.$i.')';
            }
            $workspace = $this->creator->create($user, $name, $user->current_workspace_id === null);
            $operation = AgencyRegistrationOperation::create([
                'tenant_id' => $current->tenant_id, 'webhook_id' => $current->id,
                'external_id' => $data['external_id'], 'email' => $data['email'],
                'user_id' => $user->id, 'workspace_id' => $workspace->id, 'user_created' => $created,
            ]);
            AgencyAccessDelivery::create([
                'tenant_id' => $current->tenant_id, 'operation_id' => $operation->id,
                'kind' => $created ? 'new_account' : 'workspace_added',
                'temporary_password' => $created ? $password : null, 'available_at' => now(),
            ]);

            return $this->result($operation, 'created');
        }, 3);
        if ($result['status'] === 'created') {
            app(AccessEmailDelivery::class)->enqueue($result['delivery_id']);
        }

        return $result;
    }

    private function result(AgencyRegistrationOperation $operation, string $status): array
    {
        $delivery = $operation->delivery;

        return [
            'status' => $status, 'operation_id' => $operation->id, 'workspace_id' => $operation->workspace_id,
            'user_created' => $operation->user_created, 'email_status' => $delivery?->status,
            'delivery_id' => $delivery?->id,
        ];
    }
}
