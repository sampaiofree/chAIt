<?php

namespace App\Services\ExternalWebhooks;

use App\Models\ExternalWebhook;
use App\Models\ExternalWebhookEvent;
use stdClass;

class WebhookEvents
{
    /** Called with the workspace and webhook locked, inside the CRM transaction. */
    public function apply(ExternalWebhook $webhook, stdClass $payload, int $receiptId, callable $process): array
    {
        if (! property_exists($payload, 'event_id')) {
            return [...$process(), 'duplicate' => false];
        }
        $id = $payload->event_id;
        if (! is_string($id) || trim($id) === '' || strlen($id) > 255) {
            throw new WebhookFailure('invalid_event_id', 'event_id deve ser um texto não vazio de até 255 bytes.');
        }
        $hash = hash('sha256', json_encode($this->canonical($payload), JSON_THROW_ON_ERROR));
        $identity = ['workspace_id' => $webhook->workspace_id, 'external_webhook_id' => $webhook->id, 'event_key' => hash('sha256', $id)];
        $event = ExternalWebhookEvent::where($identity)->lockForUpdate()->first();
        if ($event) {
            if (! hash_equals($event->payload_hash, $hash)) {
                throw new WebhookFailure('event_conflict', 'event_id já utilizado com outro conteúdo.', 409);
            }
            if (! $event->completed_at) {
                throw new WebhookFailure('event_in_progress', 'Evento em processamento. Tente novamente.', 503);
            }

            return [...$event->result, 'duplicate' => true, 'original_receipt_id' => $event->receipt_id];
        }
        $event = ExternalWebhookEvent::create([...$identity, 'payload_hash' => $hash, 'receipt_id' => $receiptId]);
        $result = $process();
        // Completion and CRM/flow effects commit together; a rollback releases the ID.
        $event->update(['result' => ['status' => $result['status'], 'warnings' => $result['warnings']], 'completed_at' => now()]);

        return [...$result, 'duplicate' => false];
    }

    private function canonical(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $properties = get_object_vars($value);
            ksort($properties, SORT_STRING);
            $object = new stdClass;
            foreach ($properties as $key => $child) {
                $object->{$key} = $this->canonical($child);
            }

            return $object;
        }

        return is_array($value) ? array_map($this->canonical(...), $value) : $value;
    }
}
