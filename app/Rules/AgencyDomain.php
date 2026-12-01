<?php

namespace App\Rules;

use App\Models\Tenant;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class AgencyDomain implements ValidationRule
{
    public function __construct(private ?int $except = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! filter_var($value, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || ! str_contains($value, '.') || filter_var($value, FILTER_VALIDATE_IP)) {
            $fail('Informe somente o domínio, sem protocolo, porta ou caminho.');

            return;
        }
        if ($value === strtolower((string) parse_url(config('app.url'), PHP_URL_HOST)) || Tenant::where('domain', $value)->when($this->except, fn ($q) => $q->whereKeyNot($this->except))->exists()) {
            $fail('Este domínio já pertence a outro ambiente.');
        }
    }
}
