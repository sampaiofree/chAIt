<?php

use App\Models\Tenant;
use App\Models\User;

// Required by seed.php only after its isolated PostgreSQL schema checks.
foreach (['alpha.localhost' => 'Agência Aurora', 'beta.localhost' => 'Agência Boreal'] as $domain => $name) {
    $tenant = Tenant::create([
        'kind' => 'agency', 'name' => $name, 'domain' => $domain,
        'support_email' => 'suporte@'.$domain,
        'terms_url' => 'https://'.$domain.'/documentos/termos',
        'privacy_url' => 'https://'.$domain.'/documentos/privacidade',
    ]);
    $principal = User::factory()->create([
        'tenant_id' => $tenant->id, 'name' => 'Administrador '.$name, 'email' => 'admin@agency.example.test',
    ]);
    $tenant->update(['principal_user_id' => $principal->id]);
}
