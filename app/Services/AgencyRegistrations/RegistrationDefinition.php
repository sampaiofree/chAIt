<?php

namespace App\Services\AgencyRegistrations;

use App\Models\AgencyRegistrationWebhook;
use App\Services\Contacts\InternationalPhone;
use App\Services\ExternalWebhooks\PayloadFields;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use stdClass;

class RegistrationDefinition
{
    public function __construct(private PayloadFields $fields) {}

    public function validate(array $input, array $sources, bool $smtpConfigured): array
    {
        $data = Validator::make($input, [
            'name' => ['required', 'string', 'max:120'],
            'status' => ['required', Rule::in(['test', 'active', 'inactive'])],
            'mappings' => ['present', 'array:name,email,external_id'],
            'mappings.*' => ['array', 'list', 'max:32'],
            'phone_parts' => ['present', 'array', 'list', 'max:30'],
            'phone_parts.*' => ['array:text,source_path'],
            'phone_parts.*.text' => ['sometimes', 'string', 'max:100', 'regex:/^[+0-9 ()-]*$/'],
            'phone_parts.*.source_path' => ['sometimes', 'array', 'list', 'min:1', 'max:32'],
            'condition' => ['present', 'nullable', 'array:source_path,value'],
            'condition.source_path' => ['required_with:condition', 'array', 'list', 'min:1', 'max:32'],
            'condition.value' => ['present_with:condition'],
        ])->validate();
        $errors = [];
        $active = $data['status'] === 'active';
        $check = function (array $path, string $key) use ($sources, $active, &$errors): void {
            foreach ($path as $segment) {
                if ((! is_string($segment) && ! is_int($segment)) || (is_int($segment) && $segment < 0)) {
                    $errors[$key] = 'Selecione um campo recebido válido.';

                    return;
                }
            }
            if ($active && ! collect($sources)->contains(fn ($source) => $source['path'] === $path)) {
                $errors[$key] = 'O campo não existe no exemplo. Receba um exemplo do evento que libera o cadastro.';
            }
        };
        foreach (['name', 'email', 'external_id'] as $target) {
            $path = $data['mappings'][$target] ?? [];
            if ($active && ! $path) {
                $errors['mappings.'.$target] = 'Mapeie este campo antes de ativar.';
            }
            if ($path) {
                $check($path, 'mappings.'.$target);
            }
        }
        $hasPhoneField = false;
        foreach ($data['phone_parts'] as $i => $part) {
            if (array_key_exists('text', $part) === array_key_exists('source_path', $part)) {
                $errors['phone_parts.'.$i] = 'Use texto fixo ou um campo recebido em cada parte.';
            } elseif (isset($part['source_path'])) {
                $hasPhoneField = true;
                $check($part['source_path'], 'phone_parts.'.$i);
            }
        }
        if ($active && ! $hasPhoneField) {
            $errors['phone_parts'] = 'Inclua um campo recebido na composição do WhatsApp.';
        }
        if ($data['condition'] !== null) {
            $check($data['condition']['source_path'], 'condition.source_path');
            $value = $data['condition']['value'] ?? null;
            if (! is_string($value) && ! is_int($value) && ! is_float($value) && ! is_bool($value)) {
                $errors['condition.value'] = 'Informe um valor de texto, número ou booleano.';
            }
            if (is_string($value) && strlen($value) > 1000) {
                $errors['condition.value'] = 'O valor da condição é muito longo.';
            }
        }
        if ($active && ! $smtpConfigured) {
            $errors['smtp'] = 'Configure o SMTP da agência antes de ativar.';
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
        $data['name'] = trim($data['name']);
        if ($data['name'] === '') {
            throw ValidationException::withMessages(['name' => 'Informe o nome do webhook.']);
        }

        return $data;
    }

    public function matches(AgencyRegistrationWebhook $webhook, stdClass $payload): bool
    {
        if ($webhook->condition === null) {
            return true;
        }
        $actual = $this->fields->resolve($payload, $webhook->condition['source_path']);
        $expected = $webhook->condition['value'];

        return (is_int($actual) || is_float($actual)) && (is_int($expected) || is_float($expected)) ? $actual == $expected : $actual === $expected;
    }

    public function resolve(AgencyRegistrationWebhook $webhook, stdClass $payload): array
    {
        $data = [];
        foreach (['name', 'email', 'external_id'] as $target) {
            $value = $this->fields->resolve($payload, $webhook->mappings[$target] ?? []);
            $data[$target] = is_string($value) || ($target === 'external_id' && is_int($value)) ? trim((string) $value) : null;
        }
        if (is_string($data['email'])) {
            $data['email'] = strtolower($data['email']);
        }
        $phone = '';
        foreach ($webhook->phone_parts as $part) {
            $value = $part['text'] ?? $this->fields->resolve($payload, $part['source_path']);
            if (! is_string($value) && ! is_int($value)) {
                $phone = '';
                break;
            }
            $phone .= $value;
        }
        $data['phone'] = app(InternationalPhone::class)->normalize($phone);

        return Validator::make($data, [
            'name' => ['required', 'string', 'max:255'], 'email' => ['required', 'email', 'max:255'],
            'external_id' => ['required', 'string', 'max:255'], 'phone' => ['required', new \App\Rules\InternationalPhone],
        ], ['phone.required' => 'A composição deve resultar em um WhatsApp válido com DDI.'])->validate();
    }
}
