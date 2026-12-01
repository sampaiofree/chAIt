<?php

use App\Models\Tenant;
use App\Models\User;
use App\Services\CreateUserWorkspace;

// Loaded at the end of the guarded browser seed to preserve existing fixture IDs.
$registrationTenant = Tenant::create([
    'kind' => 'agency', 'name' => 'Agência Cadastro', 'domain' => 'registration.localhost',
]);
$registrationPrincipal = User::factory()->create([
    'tenant_id' => $registrationTenant->id, 'name' => 'Administrador Cadastro', 'email' => 'admin@agency.example.test',
]);
$registrationTenant->update(['principal_user_id' => $registrationPrincipal->id]);

$temporaryTenant = Tenant::where('domain', 'beta.localhost')->firstOrFail();
$temporaryUser = User::factory()->create([
    'tenant_id' => $temporaryTenant->id, 'name' => 'Primeiro acesso', 'email' => 'temporario@example.test',
    'password' => 'AcessoTeste-123!', 'must_change_password' => true,
]);
app(CreateUserWorkspace::class)->create($temporaryUser, 'Workspace de Primeiro acesso', true);
