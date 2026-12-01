<?php

namespace App\Http\Controllers\Agency;

use App\Http\Controllers\Controller;
use App\Models\AgencyAccessDelivery;
use App\Models\AgencyRegistrationOperation;
use App\Models\AgencyRegistrationReceipt;
use App\Models\AgencyRegistrationWebhook;
use App\Models\User;
use App\Services\AgencyRegistrations\AccessEmailDelivery;
use App\Services\AgencyRegistrations\RegistrationDefinition;
use App\Services\AgencyRegistrations\RegistrationProcessor;
use App\Services\ExternalWebhooks\PayloadFields;
use App\Services\ExternalWebhooks\WebhookFailure;
use App\Services\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class RegistrationWebhookController extends Controller
{
    public function index(Request $request)
    {
        return Inertia::render('agency/registration-webhooks', [
            'webhooks' => AgencyRegistrationWebhook::orderBy('name')->get()->map(fn ($item) => $this->summary($item)),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:120']]);
        $secret = bin2hex(random_bytes(32));
        $item = AgencyRegistrationWebhook::create([
            'name' => trim($data['name']), 'secret' => $secret, 'secret_hash' => hash('sha256', $secret),
            'mappings' => [], 'phone_parts' => [], 'payload_fields' => [],
        ]);

        return response()->json(['data' => $this->summary($item)], 201);
    }

    public function edit(AgencyRegistrationWebhook $registration)
    {
        return Inertia::render('agency/registration-webhook-editor', ['webhook' => $this->snapshot($registration)]);
    }

    public function poll(AgencyRegistrationWebhook $registration)
    {
        return response()->json(['data' => $this->snapshot($registration)])->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, AgencyRegistrationWebhook $registration, RegistrationDefinition $definition)
    {
        $smtp = filled($registration->tenant->smtp_settings['password'] ?? null);
        $data = $definition->validate($request->all(), $registration->payload_fields, $smtp);
        $registration->update($data);

        return response()->json(['data' => $this->snapshot($registration->fresh())]);
    }

    public function rotate(AgencyRegistrationWebhook $registration)
    {
        $secret = bin2hex(random_bytes(32));
        $registration->update(['secret' => $secret, 'secret_hash' => hash('sha256', $secret)]);

        return response()->json(['data' => $this->snapshot($registration->fresh())]);
    }

    public function capture(AgencyRegistrationWebhook $registration)
    {
        $this->testMode($registration);
        $registration->update(['capture_until' => now()->addMinutes(10)]);

        return response()->json(['data' => $this->snapshot($registration)]);
    }

    public function sample(Request $request, AgencyRegistrationWebhook $registration, PayloadFields $fields)
    {
        $this->testMode($registration);
        $input = $request->validate(['payload' => ['required', 'string']]);
        try {
            $payload = $fields->parse($input['payload']);
            $registration->update(['sample_payload' => $input['payload'], 'payload_fields' => $fields->extract($payload), 'sample_received_at' => now(), 'capture_until' => null]);
        } catch (WebhookFailure $error) {
            return $this->failure($error);
        }

        return response()->json(['data' => $this->snapshot($registration)]);
    }

    public function clearSample(AgencyRegistrationWebhook $registration)
    {
        $this->testMode($registration);
        $registration->update(['sample_payload' => null, 'payload_fields' => [], 'capture_until' => null, 'sample_received_at' => null]);

        return response()->json(['data' => $this->snapshot($registration)]);
    }

    public function simulate(Request $request, AgencyRegistrationWebhook $registration, PayloadFields $fields, RegistrationDefinition $definition)
    {
        $input = $request->validate(['payload' => ['required', 'string']]);
        try {
            $payload = $fields->parse($input['payload']);
            $config = $definition->validate([...$request->all(), 'status' => 'active'], $fields->extract($payload), true);
            $preview = clone $registration;
            $preview->fill($config);
            if (! $definition->matches($preview, $payload)) {
                return response()->json(['data' => ['status' => 'ignored', 'reason' => 'condition']]);
            }
            $data = $definition->resolve($preview, $payload);
            $user = User::where('tenant_id', $registration->tenant_id)->whereRaw('LOWER(email) = ?', [$data['email']])->first();
            $operation = AgencyRegistrationOperation::where('webhook_id', $registration->id)->where('external_id', $data['external_id'])->first();

            return response()->json(['data' => [
                'status' => $operation ? ($operation->email === $data['email'] ? 'duplicate' : 'conflict') : ($user?->access_blocked_at ? 'account_unavailable' : 'simulated'),
                'fields' => $data, 'user_exists' => $user !== null,
                'action' => $user ? 'existing_account_new_workspace' : 'new_account_and_workspace',
            ]]);
        } catch (WebhookFailure $error) {
            return $this->failure($error);
        }
    }

    public function retry(AgencyRegistrationWebhook $registration, int $delivery, AccessEmailDelivery $emails)
    {
        $item = AgencyAccessDelivery::whereKey($delivery)->whereHas('operation', fn ($q) => $q->where('webhook_id', $registration->id))->firstOrFail();
        $emails->retry($item);

        return response()->json(['data' => $this->snapshot($registration)]);
    }

    public function receive(Request $request, string $registrationKey, TenantContext $context, PayloadFields $fields, RegistrationProcessor $processor)
    {
        $receipt = null;
        try {
            if (! $context->current()->isAgency() || ! preg_match('/\A[a-f0-9]{64}\z/', $registrationKey)) {
                return response()->json(['error' => ['code' => 'not_found']], 404);
            }
            $webhook = AgencyRegistrationWebhook::where('secret_hash', hash('sha256', $registrationKey))->first();
            if (! $webhook) {
                return response()->json(['error' => ['code' => 'not_found']], 404);
            }
            $bucket = 'agency-registration:'.$webhook->id;
            if (RateLimiter::tooManyAttempts($bucket, config('external-webhooks.requests_per_minute'))) {
                return response()->json(['error' => ['code' => 'rate_limited']], 429)->header('Retry-After', (string) RateLimiter::availableIn($bucket));
            }
            RateLimiter::hit($bucket, 60);
            $receipt = AgencyRegistrationReceipt::create(['webhook_id' => $webhook->id, 'status' => 'received']);
            if ($webhook->status === 'inactive') {
                $result = ['status' => 'ignored', 'reason' => 'inactive'];
            } else {
                if (! $request->isJson()) {
                    throw new WebhookFailure('unsupported_media_type', 'Envie Content-Type: application/json.', 415);
                }
                $payload = $fields->parse($request->getContent());
                if ($webhook->status === 'test') {
                    if ($webhook->capture_until?->isFuture()) {
                        $webhook->update(['sample_payload' => $request->getContent(), 'payload_fields' => $fields->extract($payload), 'sample_received_at' => now(), 'capture_until' => null]);
                    }
                    $result = ['status' => 'captured'];
                } else {
                    $result = $processor->process($webhook, $payload);
                }
            }
            $receipt->update(['status' => $result['status'], 'operation_id' => $result['operation_id'] ?? null]);
            unset($result['delivery_id']);

            return response()->json(['data' => [...$result, 'receipt_id' => $receipt->id]], $result['status'] === 'created' ? 201 : 200);
        } catch (ValidationException $error) {
            $receipt?->update(['status' => 'error', 'error_code' => 'invalid_fields', 'errors' => $error->errors()]);

            return response()->json(['error' => ['code' => 'invalid_fields', 'message' => 'Confira os campos obrigatórios e a composição do WhatsApp.', 'fields' => $error->errors()]], 422);
        } catch (WebhookFailure $error) {
            $receipt?->update(['status' => 'error', 'error_code' => $error->errorCode]);

            return $this->failure($error);
        } catch (\Throwable $error) {
            // Never log SQL bindings, payloads, temporary passwords or secret URLs.
            Log::error('Agency registration reception failed.', ['exception_type' => $error::class]);

            return response()->json(['error' => ['code' => 'internal_error', 'message' => 'Não foi possível concluir o cadastro. Tente novamente.']], 500);
        }
    }

    private function summary(AgencyRegistrationWebhook $item): array
    {
        return $item->only(['id', 'name', 'status']) + ['url' => $item->endpointUrl()];
    }

    private function snapshot(AgencyRegistrationWebhook $item): array
    {
        $receipts = AgencyRegistrationReceipt::where('webhook_id', $item->id)->with('operation.delivery', 'operation.workspace')->latest('id')->limit(30)->get()->map(fn ($receipt) => [
            ...$receipt->only(['id', 'status', 'error_code', 'errors', 'created_at']),
            'email' => $receipt->operation?->email, 'workspace_name' => $receipt->operation?->workspace?->name,
            'delivery' => $receipt->operation?->delivery?->only(['id', 'status', 'attempts', 'available_at', 'sent_at', 'last_error_code']),
        ]);

        return [
            ...$this->summary($item), ...$item->only(['mappings', 'phone_parts', 'condition', 'payload_fields', 'sample_received_at', 'capture_until']),
            'sample_payload' => $item->sample_payload, 'receipts' => $receipts,
            'smtp_configured' => filled($item->tenant->smtp_settings['password'] ?? null),
        ];
    }

    private function testMode(AgencyRegistrationWebhook $item): void
    {
        if ($item->status !== 'test') {
            throw ValidationException::withMessages(['status' => 'Coloque o webhook em Teste antes de receber ou apagar um exemplo.']);
        }
    }

    private function failure(WebhookFailure $error)
    {
        return response()->json(['message' => $error->getMessage(), 'error' => ['code' => $error->errorCode, 'message' => $error->getMessage()]], $error->httpStatus);
    }
}
